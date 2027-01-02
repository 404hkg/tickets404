<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\DomainObjects\Enums\ProductPriceType;
use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Services\Domain\CommunityRules\CommunityRuleAgreementVerifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FerryCheckoutService
{
    private const BOOKING_ACTIVE = ['RESERVED', 'CONFIRMED'];

    public function __construct(
        private readonly FerryBookingRepository $bookings,
        private readonly CommunityRuleAgreementVerifier $agreementVerifier,
        private readonly FerryWaitlistService $waitlist,
        private readonly ProvisionalFerrySailingService $provisionalSailings,
        private readonly FerryBookingCleanupService $bookingCleanup,
    ) {}

    public function requirements(int $eventId, ?int $orderId = null): array
    {
        $this->releaseInactiveBookings($eventId);

        $sailings = $this->visibleSailings($eventId);
        $event = DB::table('events')->where('id', $eventId)->first(['timezone', 'ferry_refund_window_hours']);
        $timezone = ($event->timezone ?? null) ?: 'UTC';
        $toEventIso = static fn (?string $date) => $date === null
            ? null
            : Carbon::parse($date, $timezone)->toIso8601String();
        $grouped = ['OUTBOUND' => [], 'RETURN' => []];
        foreach ($sailings as $sailing) {
            $remainingSeats = $this->waitlist->availableSeats($eventId, (int) $sailing->id);
            $ownBookings = $orderId === null ? 0 : $this->bookings->activeBookings($eventId)
                ->where('attendee_ferry_bookings.order_id', $orderId)
                ->where('attendee_ferry_bookings.ferry_sailing_id', $sailing->id)
                ->count();
            $remainingSeats += $ownBookings;
            if ($sailing->confirmation_status === 'PROVISIONAL') {
                $ownOptIns = $orderId === null ? 0 : DB::table('attendee_ferry_bookings')
                    ->where('order_id', $orderId)
                    ->where('provisional_sailing_id', $sailing->id)
                    ->whereIn('status', self::BOOKING_ACTIVE)
                    ->count();
                $remainingSeats = min(
                    $remainingSeats,
                    max(0, (int) $sailing->capacity - (int) $sailing->staff_hold - $this->activeOptInCount((int) $sailing->id) + $ownOptIns),
                );
            }
            $refundWindow = $sailing->refund_window_hours ?? $event->ferry_refund_window_hours ?? null;
            $grouped[$sailing->direction][] = [
                'id' => (int) $sailing->id,
                'direction' => $sailing->direction,
                'departs_at' => $toEventIso($sailing->departs_at),
                'arrives_at' => $toEventIso($sailing->arrives_at),
                'arrival_label' => $sailing->arrival_label,
                'boat_name' => $sailing->boat_name,
                'capacity' => (int) $sailing->capacity,
                'staff_hold' => (int) $sailing->staff_hold,
                'remaining_seats' => $remainingSeats,
                'confirmation_status' => $sailing->confirmation_status,
                'min_passengers' => $sailing->min_passengers === null ? null : (int) $sailing->min_passengers,
                'confirmation_deadline_at' => $toEventIso($sailing->confirmation_deadline_at),
                'paid_opt_in_count' => $this->paidOptInCount((int) $sailing->id),
                'is_provisional' => $sailing->confirmation_status === 'PROVISIONAL',
                'refund_window_hours' => $refundWindow === null ? null : (int) $refundWindow,
                'price' => (float) $sailing->price,
                'description' => $sailing->description,
                'departure_pier' => [
                    'name' => $sailing->departure_pier_name,
                    'colour' => $sailing->departure_pier_colour,
                    'symbol' => $sailing->departure_pier_symbol,
                    'is_tbc' => filter_var($sailing->departure_pier_is_tbc, FILTER_VALIDATE_BOOLEAN),
                    'short_description' => $sailing->departure_pier_short_description,
                ],
            ];
        }

        $settings = DB::table('event_community_rule_settings')->where('event_id', $eventId)->first();

        return [
            'sailings' => $grouped,
            'community_rules' => [
                'settings' => [
                    'is_enabled' => filter_var($settings->is_enabled ?? false, FILTER_VALIDATE_BOOLEAN),
                    'confirmation_phrase' => $settings->confirmation_phrase ?? "I'll respect the island",
                    'phrase_mode' => $settings->phrase_mode ?? 'SINGLE',
                    'rules_version' => (int) ($settings->rules_version ?? 1),
                ],
                'rules' => DB::table('event_community_rules')
                    ->where('event_id', $eventId)
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'title', 'body', 'short_reminder', 'is_group_only', 'sort_order', 'confirmation_phrase', 'quiz_question', 'quiz_options', 'quiz_correct_answer'])
                    ->map(fn ($rule) => [
                        'id' => (int) $rule->id,
                        'title' => $rule->title,
                        'body' => $rule->body,
                        'short_reminder' => $rule->short_reminder,
                        'is_group_only' => filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN),
                        'confirmation_phrase' => filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN) ? null : $rule->confirmation_phrase,
                        'quiz_question' => $rule->quiz_question,
                        'quiz_options' => $this->decodeQuizOptions($rule->quiz_options),
                        'quiz_correct_answer' => $rule->quiz_correct_answer === null ? null : (int) $rule->quiz_correct_answer,
                        'sort_order' => (int) $rule->sort_order,
                    ])
                    ->all(),
            ],
        ];
    }

    public function quote(OrderDomainObject $order, Collection $products): float
    {
        $event = DB::table('events')->where('id', $order->getEventId())->lockForUpdate()->first() ?? abort(404);
        $nonGuestProductIds = $this->nonGuestProductIds($order->getEventId());
        $ticketPriceIds = $order->getOrderItems()
            ->filter(fn ($item) => $item->getProductType() === ProductType::TICKET->name
                && ! in_array($item->getProductId(), $nonGuestProductIds, true))
            ->map(fn ($item) => $item->getProductPriceId())->all();
        $existingAttendees = $order->getEmail() === null
            ? collect()
            : DB::table('attendees')->where('order_id', $order->getId())->orderBy('id')->get();
        $existingBookings = $order->getEmail() === null
            ? collect()
            : $this->existingBookings($order->getId());
        $selections = collect();
        $sailingMetadata = DB::table('event_ferry_sailings')->where('event_id', $order->getEventId())
            ->whereIn('id', collect($products)->flatMap(fn ($product) => array_merge(
                array_values($product->ferry_sailings ?? []),
                array_values($product->ferry_backup_sailings ?? []),
            ))->filter()->unique())->get(['id', 'confirmation_status'])->keyBy('id');
        foreach ($products as $product) {
            if (! in_array($product->product_price_id, $ticketPriceIds, true)) {
                continue;
            }
            $key = $existingAttendees->search(fn ($attendee) => (int) $attendee->product_price_id === $product->product_price_id
                && ($product->seat_uid === null || $attendee->seat_uid === $product->seat_uid));
            $attendee = $key === false ? null : $existingAttendees->pull($key);
            foreach (['OUTBOUND', 'RETURN'] as $direction) {
                $booking = $attendee === null ? null : $existingBookings->get($attendee->id.':'.$direction);
                $id = $product->ferry_sailings[$direction] ?? null;
                if ($id !== null && ($sailingMetadata[$id]->confirmation_status ?? null) === 'PROVISIONAL') {
                    $id = $product->ferry_backup_sailings[$direction] ?? $id;
                }
                if ($id === null && $booking && FerryDeparture::hasDeparted($booking, $event->timezone ?: 'UTC')) {
                    $id = $booking->ferry_sailing_id;
                }
                if ($id === null) {
                    continue;
                }
                $selections->push([
                    'sailing_id' => (int) $id,
                    'booking' => $booking,
                ]);
            }
        }
        $ids = $selections->pluck('sailing_id')->unique();
        $prices = DB::table('event_ferry_sailings')->where('event_id', $order->getEventId())
            ->whereIn('id', $ids)->whereNull('deleted_at')->pluck('price', 'id');

        return round($selections->sum(function ($selection) use ($prices) {
            $booking = $selection['booking'];
            if ($booking && filter_var($booking->price_fixed, FILTER_VALIDATE_BOOLEAN)
                && (int) $booking->ferry_sailing_id === $selection['sailing_id']) {
                return (float) $booking->price;
            }

            return (float) ($prices[$selection['sailing_id']] ?? 0);
        }), 2);
    }

    public function saveForAttendees(OrderDomainObject $order, Collection $createdProductData, ?array $communityRules): void
    {
        $event = DB::table('events')->where('id', $order->getEventId())->lockForUpdate()->first() ?? abort(404);
        $this->releaseInactiveBookings($order->getEventId());
        $existingBookings = $this->existingBookings($order->getId());

        $attendeeShortIds = $createdProductData
            ->pluck('shortId')
            ->filter()
            ->values();

        $attendees = DB::table('attendees')
            ->whereIn('short_id', $attendeeShortIds)
            ->where('order_id', $order->getId())
            ->get()
            ->keyBy('short_id');
        $nonGuestProductIds = $this->nonGuestProductIds($order->getEventId());
        $count = $attendees
            ->reject(fn ($attendee) => in_array((int) $attendee->product_id, $nonGuestProductIds, true))
            ->count();
        $selectedByDirection = ['OUTBOUND' => [], 'RETURN' => []];
        $waitlistSelections = ['OUTBOUND' => [], 'RETURN' => []];

        foreach ($createdProductData as $productData) {
            if ($productData->shortId === null) {
                continue;
            }
            $attendee = $attendees->get($productData->shortId);
            if ($attendee === null) {
                throw ValidationException::withMessages([
                    'products' => __('Every submitted ticket must correspond to an attendee.'),
                ]);
            }
            if (in_array((int) $attendee->product_id, $nonGuestProductIds, true)) {
                continue;
            }
            $selections = $productData->productRequestData->ferry_sailings ?? [];
            $waitlist = $productData->productRequestData->ferry_waitlist ?? [];
            $backups = $productData->productRequestData->ferry_backup_sailings ?? [];
            $refundChoices = $productData->productRequestData->ferry_refund_if_not_running ?? [];
            foreach (['OUTBOUND', 'RETURN'] as $direction) {
                $sailingId = $selections[$direction] ?? null;
                $previous = $existingBookings->get($attendee->id.':'.$direction);
                if ($sailingId === null && $previous && FerryDeparture::hasDeparted($previous, $event->timezone ?: 'UTC')) {
                    $sailingId = $previous->ferry_sailing_id;
                }
                $selectedByDirection[$direction][] = [
                    'attendee' => $attendee,
                    'sailing_id' => $sailingId,
                    'backup_sailing_id' => $backups[$direction] ?? null,
                    'refund_if_not_running' => filter_var($refundChoices[$direction] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];
                $waitlistSelection = $waitlist[$direction] ?? null;
                if ($waitlistSelection !== null) {
                    $key = (int) $waitlistSelection['sailing_id'].':'.$waitlistSelection['preference'];
                    $waitlistSelections[$direction][$key] ??= [
                        'sailing_id' => (int) $waitlistSelection['sailing_id'],
                        'preference' => $waitlistSelection['preference'],
                        'attendee_ids' => [],
                    ];
                    $waitlistSelections[$direction][$key]['attendee_ids'][] = (int) $attendee->id;
                }
            }
        }

        foreach (['OUTBOUND', 'RETURN'] as $direction) {
            $visibleSailings = $this->visibleSailings($order->getEventId(), $direction);
            if ($visibleSailings->isEmpty()) {
                continue;
            }

            foreach ($selectedByDirection[$direction] as $selection) {
                if (! $selection['sailing_id']) {
                    throw ValidationException::withMessages([
                        'products' => __('Please select a sailing for each attendee.'),
                    ]);
                }
            }
        }

        $sailingIds = collect($selectedByDirection)
            ->flatten(1)
            ->flatMap(fn ($selection) => [$selection['sailing_id'], $selection['backup_sailing_id']])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        $lockedSailings = DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.event_id', $order->getEventId())
            ->whereIn('event_ferry_sailings.id', $sailingIds)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->whereNull('event_ferry_piers.deleted_at')
            ->where('event_ferry_sailings.is_hidden', false)
            ->orderBy('event_ferry_sailings.id')
            ->lockForUpdate()
            ->get([
                'event_ferry_sailings.id',
                'event_ferry_sailings.direction',
                'event_ferry_sailings.departs_at',
                'event_ferry_sailings.capacity',
                'event_ferry_sailings.staff_hold',
                'event_ferry_sailings.price',
                'event_ferry_sailings.confirmation_status',
                'event_ferry_sailings.min_passengers',
                'event_ferry_sailings.confirmation_deadline_at',
            ])
            ->keyBy('id');

        if ($lockedSailings->count() !== $sailingIds->count()) {
            throw ValidationException::withMessages([
                'products' => __('Please select a visible sailing for each attendee.'),
            ]);
        }

        foreach (['OUTBOUND', 'RETURN'] as $direction) {
            foreach ($selectedByDirection[$direction] as $selection) {
                if ($selection['sailing_id'] === null) {
                    if ($selection['refund_if_not_running'] || $selection['backup_sailing_id'] !== null) {
                        throw ValidationException::withMessages([
                            'products' => __('Please select an available ferry sailing.'),
                        ]);
                    }

                    continue;
                }
                $sailing = $lockedSailings->get((int) $selection['sailing_id']);
                $backup = $selection['backup_sailing_id'] === null
                    ? null : $lockedSailings->get((int) $selection['backup_sailing_id']);
                if ($sailing->confirmation_status === 'PROVISIONAL') {
                    if (($backup === null && ! $selection['refund_if_not_running'])
                        || ($backup !== null && ($selection['refund_if_not_running'] || $backup->confirmation_status !== 'CONFIRMED'
                        || $backup->direction !== $direction || (int) $backup->id === (int) $sailing->id))) {
                        throw ValidationException::withMessages([
                            'products' => __('Please choose a confirmed backup sailing or a refund for each provisional sailing.'),
                        ]);
                    }
                    $previous = $existingBookings->get($selection['attendee']->id.':'.$direction);
                    $sameOptIn = $previous && (int) $previous->provisional_sailing_id === (int) $sailing->id;
                    if (! $sameOptIn && $this->activeOptInCount((int) $sailing->id) >= (int) $sailing->capacity - (int) $sailing->staff_hold) {
                        throw ValidationException::withMessages([
                            'products' => __('The provisional sailing has reached its opt-in capacity.'),
                        ]);
                    }
                    if ($backup !== null && FerryDeparture::hasDeparted($backup, $event->timezone ?: 'UTC')) {
                        throw ValidationException::withMessages([
                            'products' => __('This ferry sailing has already departed. Please choose a later sailing.'),
                        ]);
                    }
                } elseif ($sailing->confirmation_status !== 'CONFIRMED' || $backup !== null || $selection['refund_if_not_running']) {
                    throw ValidationException::withMessages([
                        'products' => __('Please select an available ferry sailing.'),
                    ]);
                }
                $previous = $existingBookings->get($selection['attendee']->id.':'.$direction);
                if (FerryDeparture::hasDeparted($sailing, $event->timezone ?: 'UTC')
                    && (! $previous || (int) $previous->ferry_sailing_id !== (int) $sailing->id)) {
                    throw ValidationException::withMessages([
                        'products' => __('This ferry sailing has already departed. Please choose a later sailing.'),
                    ]);
                }
            }
        }
        $previousSailingIds = $existingBookings->pluck('ferry_sailing_id')->map(fn ($id) => (int) $id)->unique()->all();
        $retainedIds = collect($selectedByDirection)->flatMap(
            fn ($selections, $direction) => collect($selections)->map(function ($selection) use ($existingBookings, $direction) {
                $previous = $existingBookings->get($selection['attendee']->id.':'.$direction);

                return $selection['sailing_id'] !== null && $previous
                    && ($selection['backup_sailing_id'] !== null || $selection['refund_if_not_running']
                        ? (int) $previous->provisional_sailing_id === (int) $selection['sailing_id']
                            && (int) $previous->ferry_sailing_id === (int) ($selection['backup_sailing_id'] ?? $selection['sailing_id'])
                            && ($selection['refund_if_not_running'] ? $previous->backup_sailing_id === null : $previous->backup_sailing_id !== null)
                        : (int) $previous->ferry_sailing_id === (int) $selection['sailing_id'])
                    ? $previous->id : null;
            }),
        )->filter()->all();
        DB::table('attendee_ferry_bookings')->where('order_id', $order->getId())
            ->whereIn('status', self::BOOKING_ACTIVE)->whereNotIn('id', $retainedIds)
            ->update(['status' => 'RELEASED', 'updated_at' => now()]);
        foreach (['OUTBOUND', 'RETURN'] as $direction) {
            foreach ($selectedByDirection[$direction] as $selection) {
                if ($selection['sailing_id'] === null) {
                    continue;
                }
                $sailing = $lockedSailings->get((int) $selection['sailing_id']);
                $provisional = $sailing->confirmation_status === 'PROVISIONAL';
                $bookingSailing = $provisional && $selection['backup_sailing_id'] !== null
                    ? $lockedSailings->get((int) $selection['backup_sailing_id'])
                    : $sailing;
                if ($sailing->direction !== $direction) {
                    throw ValidationException::withMessages([
                        'products' => __('Please select a sailing for each attendee.'),
                    ]);
                }
                $previous = $existingBookings->get($selection['attendee']->id.':'.$direction);
                if ($previous && in_array($previous->id, $retainedIds, true)) {
                    DB::table('attendee_ferry_bookings')->where('id', $previous->id)->update([
                        'price' => filter_var($previous->price_fixed, FILTER_VALIDATE_BOOLEAN) ? $previous->price : $bookingSailing->price,
                        'provisional_sailing_id' => $provisional ? $sailing->id : null,
                        'backup_sailing_id' => $provisional ? $selection['backup_sailing_id'] : null,
                        'refund_if_not_running' => $provisional && $selection['refund_if_not_running'],
                        'provisional_paid_at' => $provisional
                            ? ($previous->provisional_paid_at ?? ($this->orderIsPaid($order)
                                ? Carbon::now($event->timezone ?: 'UTC')->toDateTimeString()
                                : null))
                            : null,
                        'status' => 'RESERVED',
                        'updated_at' => now(),
                    ]);

                    continue;
                }
                if ($provisional && $this->activeOptInCount((int) $sailing->id) >= (int) $sailing->capacity - (int) $sailing->staff_hold) {
                    throw ValidationException::withMessages([
                        'products' => __('The provisional sailing has reached its opt-in capacity.'),
                    ]);
                }
                if ($this->waitlist->availableSeats($order->getEventId(), (int) $bookingSailing->id) < 1) {
                    throw ValidationException::withMessages([
                        'products' => __('The selected ferry sailing is full.'),
                    ]);
                }
                DB::table('attendee_ferry_bookings')->insert([
                    'event_id' => $order->getEventId(),
                    'order_id' => $order->getId(),
                    'attendee_id' => $selection['attendee']->id,
                    'direction' => $direction,
                    'ferry_sailing_id' => $bookingSailing->id,
                    'provisional_sailing_id' => $provisional ? $sailing->id : null,
                    'backup_sailing_id' => $provisional ? $selection['backup_sailing_id'] : null,
                    'refund_if_not_running' => $provisional && $selection['refund_if_not_running'],
                    'provisional_paid_at' => $provisional && $this->orderIsPaid($order)
                        ? Carbon::now($event->timezone ?: 'UTC')->toDateTimeString()
                        : null,
                    'price' => $bookingSailing->price,
                    'price_fixed' => false,
                    'status' => 'RESERVED',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $this->saveCommunityRuleAgreement($order, $communityRules, $count);
        $this->assertCheckoutRequirementsMet($order);
        foreach ($waitlistSelections as $directionSelections) {
            foreach ($directionSelections as $selection) {
                $this->waitlist->joinFromCheckout(
                    $order->getEventId(),
                    $selection['sailing_id'],
                    $order->getId(),
                    $selection['attendee_ids'],
                    $selection['preference'],
                );
            }
        }
        foreach ($previousSailingIds as $previousSailingId) {
            $this->waitlist->processAvailableSeats($order->getEventId(), $previousSailingId);
        }
        if ($this->orderIsPaid($order)) {
            $this->provisionalSailings->processPaidOrder($order->getId());
        }
    }

    public function assertCheckoutRequirementsMet(OrderDomainObject $order): void
    {
        DB::table('events')->where('id', $order->getEventId())->lockForUpdate()->first() ?? abort(404);
        $this->releaseInactiveBookings($order->getEventId());
        if (($order->isOrderReserved() || $order->isOrderAwaitingOfflinePayment())
            && DB::table('attendee_ferry_bookings as cancelled')
                ->join('event_ferry_sailings as cancelled_sailings', 'cancelled_sailings.id', '=', 'cancelled.ferry_sailing_id')
                ->where('cancelled.order_id', $order->getId())
                ->where('cancelled.status', 'RELEASED')
                ->where('cancelled.refund_if_not_running', true)
                ->where('cancelled_sailings.confirmation_status', 'CANCELLED_NOT_MET')
                ->whereNotExists(fn ($active) => $active->selectRaw('1')->from('attendee_ferry_bookings as active')
                    ->whereColumn('active.attendee_id', 'cancelled.attendee_id')
                    ->whereColumn('active.direction', 'cancelled.direction')
                    ->whereIn('active.status', self::BOOKING_ACTIVE))
                ->exists()) {
            throw ValidationException::withMessages([
                'ferry_sailings' => $this->checkoutError($order, __('Please select an available ferry sailing.')),
            ]);
        }
        $requiredDirections = collect(['OUTBOUND', 'RETURN'])
            ->filter(fn ($direction) => $this->visibleSailings($order->getEventId(), $direction)->isNotEmpty());
        $bookingDirections = DB::table('attendee_ferry_bookings')->where('order_id', $order->getId())
            ->whereIn('status', self::BOOKING_ACTIVE)->distinct()->pluck('direction');
        $requiredDirections = $requiredDirections->merge($bookingDirections)->unique()->values();
        $settings = DB::table('event_community_rule_settings')->where('event_id', $order->getEventId())->first();
        $rulesEnabled = filter_var($settings?->is_enabled ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($requiredDirections->isEmpty() && ! $rulesEnabled) {
            return;
        }

        $nonGuestProductIds = $this->nonGuestProductIds($order->getEventId());
        $attendees = DB::table('attendees')->where('order_id', $order->getId())
            ->whereNotIn('product_id', $nonGuestProductIds)->get(['id']);
        if ($attendees->isEmpty() && $this->hasGuestItems($order->getId(), $nonGuestProductIds)) {
            throw ValidationException::withMessages([
                'order' => $this->checkoutError($order, __('Attendees must be provided before checkout can continue.')),
            ]);
        }

        foreach ($requiredDirections as $direction) {
            $activeBookings = DB::table('attendee_ferry_bookings')
                ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
                ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
                ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
                ->where('attendee_ferry_bookings.order_id', $order->getId())
                ->where('attendee_ferry_bookings.direction', $direction)
                ->where('event_ferry_sailings.event_id', $order->getEventId())
                ->where('event_ferry_sailings.direction', $direction)
                ->whereIn('attendee_ferry_bookings.status', self::BOOKING_ACTIVE)
                ->whereNull('event_ferry_sailings.deleted_at')
                ->whereNull('event_ferry_piers.deleted_at')
                ->where('event_ferry_sailings.is_hidden', false)
                ->where(function ($query) {
                    $query->where(function ($reserved) {
                        $reserved->where('orders.status', 'RESERVED')
                            ->where('orders.reserved_until', '>', now());
                    })
                        ->orWhere('orders.status', 'AWAITING_OFFLINE_PAYMENT')
                        ->orWhere(function ($completed) {
                            $completed->where('orders.status', 'COMPLETED')
                                ->whereIn('orders.payment_status', ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'])
                                ->where(function ($refund) {
                                    $refund->whereNull('orders.refund_status')
                                        ->orWhere('orders.refund_status', '!=', 'REFUNDED')
                                        ->orWhereExists(fn ($requests) => $requests->selectRaw('1')->from('order_refund_requests')
                                            ->whereColumn('order_refund_requests.order_id', 'orders.id')
                                            ->where('order_refund_requests.status', 'COMPLETED')
                                            ->where('order_refund_requests.keeps_ferry_bookings', true));
                                });
                        });
                })
                ->distinct()
                ->get([
                    'attendee_ferry_bookings.attendee_id',
                    'event_ferry_sailings.price as current_price',
                    'attendee_ferry_bookings.price',
                    'attendee_ferry_bookings.price_fixed',
                ]);
            if (($order->isOrderReserved() || $order->isOrderAwaitingOfflinePayment())
                && $activeBookings->contains(fn ($booking) => ! filter_var($booking->price_fixed, FILTER_VALIDATE_BOOLEAN)
                && (float) $booking->price !== (float) $booking->current_price)) {
                throw ValidationException::withMessages([
                    'ferry_sailings' => $order->isOrderAwaitingOfflinePayment()
                        ? __('Ferry prices have changed. Please contact the event organizer to resolve this.')
                        : __('Ferry prices have changed. Please review your ferry selections.'),
                ]);
            }
            $bookedAttendees = $activeBookings->pluck('attendee_id')->map(fn ($id) => (int) $id)->all();
            $expectedAttendees = $attendees->pluck('id')->map(fn ($id) => (int) $id)->all();
            sort($bookedAttendees);
            sort($expectedAttendees);
            if ($bookedAttendees !== $expectedAttendees) {
                throw ValidationException::withMessages([
                    'ferry_sailings' => $this->checkoutError($order, __('Every attendee must have an active ferry booking for each required direction.')),
                ]);
            }
        }

        if ($bookingDirections->isNotEmpty()) {
            $itemTotal = (float) DB::table('order_items')->where('order_id', $order->getId())->sum('total_gross');
            if (round($itemTotal + $this->totalForOrder($order->getId()), 2) !== round($order->getTotalGross(), 2)) {
                throw ValidationException::withMessages([
                    'ferry_sailings' => $this->checkoutError($order, __('The payment amount has changed. Please review your order.')),
                ]);
            }
        }

        if (! $rulesEnabled) {
            return;
        }
        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $order->getId())->first();
        $rules = $this->applicableRules($order->getEventId(), $attendees->count());
        $agreedRuleIds = $agreement
            ? array_values(array_unique(json_decode((string) $agreement->agreed_rule_ids, true) ?? []))
            : [];
        $rulePhrases = $agreement ? json_decode((string) ($agreement->rule_confirmation_phrases ?? ''), true) : null;
        $quizAnswers = $agreement ? json_decode((string) ($agreement->quiz_answers ?? ''), true) : null;

        if (
            ! $agreement
            || (int) $agreement->rules_version !== (int) $settings->rules_version
            || ! $this->agreementVerifier->matches(
                $settings,
                $rules,
                $agreedRuleIds,
                $agreement->confirmation_phrase,
                is_array($rulePhrases) ? $rulePhrases : [],
                is_array($quizAnswers) ? $quizAnswers : [],
            )
        ) {
            throw ValidationException::withMessages([
                'community_rules' => $this->checkoutError($order, __('Please acknowledge all required community rules and enter the confirmation phrase.')),
            ]);
        }
    }

    private function nonGuestProductIds(int $eventId): array
    {
        return DB::table('products')
            ->where('event_id', $eventId)
            ->where(fn ($query) => $query->where('is_addon_only', true)
                ->orWhere('type', ProductPriceType::DONATION->name))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function hasGuestItems(int $orderId, array $nonGuestProductIds): bool
    {
        return DB::table('order_items')
            ->where('order_id', $orderId)
            ->where('product_type', ProductType::TICKET->name)
            ->whereNotIn('product_id', $nonGuestProductIds)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function checkoutError(OrderDomainObject $order, string $message): string
    {
        return $order->isOrderAwaitingOfflinePayment()
            ? __('Please contact the event organizer to resolve this order.')
            : $message;
    }

    private function existingBookings(int $orderId): Collection
    {
        return DB::table('attendee_ferry_bookings')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
            ->where('attendee_ferry_bookings.order_id', $orderId)
            ->whereIn('attendee_ferry_bookings.status', self::BOOKING_ACTIVE)
            ->get(['attendee_ferry_bookings.*', 'event_ferry_sailings.departs_at'])
            ->keyBy(fn ($booking) => $booking->attendee_id.':'.$booking->direction);
    }

    public function totalForOrder(int $orderId): float
    {
        return (float) DB::table('attendee_ferry_bookings')
            ->where('order_id', $orderId)
            ->whereIn('status', self::BOOKING_ACTIVE)
            ->sum('price');
    }

    private function orderIsPaid(OrderDomainObject $order): bool
    {
        return $order->isOrderCompleted()
            && in_array($order->getPaymentStatus(), ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'], true);
    }

    public function hasBookings(int $orderId): bool
    {
        return DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->exists();
    }

    public function hasActiveBookings(int $orderId): bool
    {
        return DB::table('attendee_ferry_bookings')->where('order_id', $orderId)
            ->whereIn('status', self::BOOKING_ACTIVE)->exists();
    }

    public function releaseInactiveBookings(int $eventId): void
    {
        $this->bookingCleanup->releaseInactiveBookings($eventId);
    }

    private function saveCommunityRuleAgreement(OrderDomainObject $order, ?array $input, int $attendeeCount): void
    {
        $settings = DB::table('event_community_rule_settings')->where('event_id', $order->getEventId())->first();
        if (! filter_var($settings?->is_enabled ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $phrase = ($settings->phrase_mode ?? 'SINGLE') === 'PER_RULE'
            ? ''
            : trim((string) ($input['confirmation_phrase'] ?? ''));
        $ruleIds = array_values(array_unique(array_map('intval', $input['agreed_rule_ids'] ?? [])));
        $rules = $this->applicableRules($order->getEventId(), $attendeeCount);
        $submittedPhrases = $input['rule_confirmation_phrases'] ?? [];
        $submittedQuizAnswers = $input['quiz_answers'] ?? [];
        if (! is_array($submittedQuizAnswers)) {
            $submittedQuizAnswers = [];
        }
        $quizAnswers = [];

        foreach ($rules as $rule) {
            $options = $this->decodeQuizOptions($rule->quiz_options);
            if ($options === null) {
                continue;
            }
            $ruleId = (int) $rule->id;
            if (! array_key_exists($ruleId, $submittedQuizAnswers) || ! is_numeric($submittedQuizAnswers[$ruleId])) {
                throw ValidationException::withMessages([
                    'community_rules.quiz_answers.'.$ruleId => __('Please answer this question.'),
                ]);
            }
            $answer = filter_var($submittedQuizAnswers[$ruleId], FILTER_VALIDATE_INT);
            if ($answer === false || $answer < 0 || ! array_key_exists($answer, $options) || $answer !== (int) $rule->quiz_correct_answer) {
                throw ValidationException::withMessages([
                    'community_rules.quiz_answers.'.$ruleId => __('Please select the correct answer.'),
                ]);
            }
            $quizAnswers[$ruleId] = $answer;
            $ruleIds[] = $ruleId;
        }

        foreach (array_keys($submittedQuizAnswers) as $ruleId) {
            if (! $rules->contains(fn ($rule) => (int) $rule->id === (int) $ruleId && $this->decodeQuizOptions($rule->quiz_options) !== null)) {
                throw ValidationException::withMessages([
                    'community_rules.quiz_answers' => __('Some selected answers do not match the current rules.'),
                ]);
            }
        }

        if (($settings->phrase_mode ?? 'SINGLE') === 'PER_RULE') {
            foreach ($rules as $rule) {
                if ($this->decodeQuizOptions($rule->quiz_options) === null
                    && ! filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN)
                    && is_string($rule->confirmation_phrase)
                    && trim($rule->confirmation_phrase) !== '') {
                    $ruleIds[] = (int) $rule->id;
                }
            }
            $ruleIds = array_values(array_unique($ruleIds));
        }

        if (! $this->agreementVerifier->matches($settings, $rules, $ruleIds, $phrase, $submittedPhrases, $quizAnswers)) {
            throw ValidationException::withMessages([
                'community_rules' => __('Please acknowledge all required community rules and enter the confirmation phrase.'),
            ]);
        }

        $rulePhrases = [];
        if (($settings->phrase_mode ?? 'SINGLE') === 'PER_RULE') {
            foreach ($rules as $rule) {
                if ($this->decodeQuizOptions($rule->quiz_options) === null
                    && ! filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN)
                    && is_string($rule->confirmation_phrase)
                    && trim($rule->confirmation_phrase) !== ''
                    && isset($submittedPhrases[$rule->id])) {
                    $rulePhrases[$rule->id] = trim($submittedPhrases[$rule->id]);
                }
            }
        }

        DB::table('order_community_rule_agreements')->updateOrInsert(
            ['order_id' => $order->getId()],
            [
                'event_id' => $order->getEventId(),
                'rules_version' => $settings->rules_version,
                'confirmation_phrase' => $phrase,
                'rule_confirmation_phrases' => ($settings->phrase_mode ?? 'SINGLE') === 'PER_RULE'
                    ? json_encode((object) $rulePhrases)
                    : null,
                'quiz_answers' => $quizAnswers === [] ? null : json_encode((object) $quizAnswers),
                'is_group_order' => $attendeeCount >= 2,
                'agreed_rule_ids' => json_encode($ruleIds),
                'accepted_at' => now(),
                'updated_at' => now(),
                ...(! DB::table('order_community_rule_agreements')->where('order_id', $order->getId())->exists()
                    ? ['created_at' => now()]
                    : []),
            ],
        );
    }

    private function applicableRules(int $eventId, int $attendeeCount): Collection
    {
        return DB::table('event_community_rules')
            ->where('event_id', $eventId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->when($attendeeCount < 2, fn ($query) => $query->where('is_group_only', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'is_group_only', 'confirmation_phrase', 'quiz_question', 'quiz_options', 'quiz_correct_answer']);
    }

    private function decodeQuizOptions(mixed $options): ?array
    {
        if (is_string($options)) {
            $options = json_decode($options, true);
        }

        return is_array($options) && count($options) >= 2 ? $options : null;
    }

    private function visibleSailings(int $eventId, ?string $direction = null): Collection
    {
        $timezone = DB::table('events')->where('id', $eventId)->value('timezone') ?: 'UTC';

        return DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.event_id', $eventId)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->whereNull('event_ferry_piers.deleted_at')
            ->where('event_ferry_sailings.is_hidden', false)
            ->whereIn('event_ferry_sailings.confirmation_status', ['CONFIRMED', 'PROVISIONAL'])
            ->when($direction, fn ($query) => $query->where('event_ferry_sailings.direction', $direction))
            ->orderBy('event_ferry_sailings.departs_at')
            ->orderBy('event_ferry_sailings.sort_order')
            ->orderBy('event_ferry_sailings.id')
            ->get([
                'event_ferry_sailings.id',
                'event_ferry_sailings.direction',
                'event_ferry_sailings.departs_at',
                'event_ferry_sailings.arrives_at',
                'event_ferry_sailings.arrival_label',
                'event_ferry_sailings.boat_name',
                'event_ferry_sailings.capacity',
                'event_ferry_sailings.staff_hold',
                'event_ferry_sailings.price',
                'event_ferry_sailings.confirmation_status',
                'event_ferry_sailings.min_passengers',
                'event_ferry_sailings.confirmation_deadline_at',
                'event_ferry_sailings.description',
                'event_ferry_sailings.refund_window_hours',
                'event_ferry_piers.name as departure_pier_name',
                'event_ferry_piers.colour as departure_pier_colour',
                'event_ferry_piers.symbol as departure_pier_symbol',
                'event_ferry_piers.is_tbc as departure_pier_is_tbc',
                'event_ferry_piers.short_description as departure_pier_short_description',
            ])->filter(fn ($sailing) => ! FerryDeparture::hasDeparted($sailing, $timezone))->values();
    }

    private function activeOptInCount(int $sailingId): int
    {
        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->where('attendee_ferry_bookings.provisional_sailing_id', $sailingId)
            ->whereIn('attendee_ferry_bookings.status', self::BOOKING_ACTIVE)
            ->whereIn('orders.status', ['RESERVED', 'AWAITING_OFFLINE_PAYMENT', 'COMPLETED'])
            ->where(fn ($query) => $query->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED'))
            ->count();
    }

    private function paidOptInCount(int $sailingId): int
    {
        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.provisional_sailing_id')
            ->where('attendee_ferry_bookings.provisional_sailing_id', $sailingId)
            ->whereIn('attendee_ferry_bookings.status', self::BOOKING_ACTIVE)
            ->whereNotNull('attendee_ferry_bookings.provisional_paid_at')
            ->whereColumn('attendee_ferry_bookings.provisional_paid_at', '<=', 'event_ferry_sailings.confirmation_deadline_at')
            ->where('orders.status', 'COMPLETED')
            ->whereIn('orders.payment_status', ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'])
            ->where(fn ($query) => $query->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED'))
            ->where('attendees.status', 'ACTIVE')
            ->count();
    }
}
