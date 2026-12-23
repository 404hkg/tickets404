<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\DomainObjects\OrderDomainObject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FerryCheckoutService
{
    private const BOOKING_ACTIVE = ['RESERVED', 'CONFIRMED'];

    public function requirements(int $eventId): array
    {
        $this->releaseInactiveBookings();

        $sailings = $this->visibleSailings($eventId);
        $grouped = ['OUTBOUND' => [], 'RETURN' => []];
        foreach ($sailings as $sailing) {
            $grouped[$sailing->direction][] = [
                'id' => (int) $sailing->id,
                'direction' => $sailing->direction,
                'departs_at' => $sailing->departs_at,
                'arrives_at' => $sailing->arrives_at,
                'arrival_label' => $sailing->arrival_label,
                'boat_name' => $sailing->boat_name,
                'capacity' => (int) $sailing->capacity,
                'staff_hold' => (int) $sailing->staff_hold,
                'remaining_seats' => $this->remainingSeats($sailing),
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
                    'rules_version' => (int) ($settings->rules_version ?? 1),
                ],
                'rules' => DB::table('event_community_rules')
                    ->where('event_id', $eventId)
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'title', 'body', 'short_reminder', 'is_group_only', 'sort_order'])
                    ->map(fn ($rule) => [
                        'id' => (int) $rule->id,
                        'title' => $rule->title,
                        'body' => $rule->body,
                        'short_reminder' => $rule->short_reminder,
                        'is_group_only' => filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN),
                        'sort_order' => (int) $rule->sort_order,
                    ])
                    ->all(),
            ],
        ];
    }

    public function saveForAttendees(OrderDomainObject $order, Collection $createdProductData, ?array $communityRules): void
    {
        DB::table('events')->where('id', $order->getEventId())->lockForUpdate()->first() ?? abort(404);

        $attendeeShortIds = $createdProductData
            ->pluck('shortId')
            ->filter()
            ->values();

        $attendees = DB::table('attendees')
            ->whereIn('short_id', $attendeeShortIds)
            ->where('order_id', $order->getId())
            ->get()
            ->keyBy('short_id');
        $count = $attendees->count();
        $selectedByDirection = ['OUTBOUND' => [], 'RETURN' => []];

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
            $selections = $productData->productRequestData->ferry_sailings ?? [];
            foreach (['OUTBOUND', 'RETURN'] as $direction) {
                $selectedByDirection[$direction][] = [
                    'attendee' => $attendee,
                    'sailing_id' => $selections[$direction] ?? null,
                ];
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
            ->pluck('sailing_id')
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
                'event_ferry_sailings.capacity',
                'event_ferry_sailings.staff_hold',
                'event_ferry_sailings.price',
            ])
            ->keyBy('id');

        if ($lockedSailings->count() !== $sailingIds->count()) {
            throw ValidationException::withMessages([
                'products' => __('Please select a visible sailing for each attendee.'),
            ]);
        }

        foreach ($lockedSailings as $sailing) {
            if ((float) $sailing->price > 0) {
                throw ValidationException::withMessages([
                    'products' => __('Paid ferry sailings are not supported in checkout yet'),
                ]);
            }
        }

        $this->releaseInactiveBookings();
        foreach (['OUTBOUND', 'RETURN'] as $direction) {
            foreach ($selectedByDirection[$direction] as $selection) {
                if ($selection['sailing_id'] === null) {
                    continue;
                }
                $sailing = $lockedSailings->get((int) $selection['sailing_id']);
                if ($sailing->direction !== $direction) {
                    throw ValidationException::withMessages([
                        'products' => __('Please select a sailing for each attendee.'),
                    ]);
                }
                if ($this->remainingSeats($sailing) < 1) {
                    throw ValidationException::withMessages([
                        'products' => __('The selected ferry sailing is full.'),
                    ]);
                }
                DB::table('attendee_ferry_bookings')->insert([
                    'event_id' => $order->getEventId(),
                    'order_id' => $order->getId(),
                    'attendee_id' => $selection['attendee']->id,
                    'direction' => $direction,
                    'ferry_sailing_id' => $sailing->id,
                    'price' => $sailing->price,
                    'status' => 'RESERVED',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $this->saveCommunityRuleAgreement($order, $communityRules, $count);
        $this->assertCheckoutRequirementsMet($order);
    }

    public function assertCheckoutRequirementsMet(OrderDomainObject $order): void
    {
        $this->releaseInactiveBookings();
        $requiredDirections = collect(['OUTBOUND', 'RETURN'])
            ->filter(fn ($direction) => $this->visibleSailings($order->getEventId(), $direction)->isNotEmpty());
        $settings = DB::table('event_community_rule_settings')->where('event_id', $order->getEventId())->first();
        $rulesEnabled = filter_var($settings?->is_enabled ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($requiredDirections->isEmpty() && ! $rulesEnabled) {
            return;
        }

        $attendees = DB::table('attendees')->where('order_id', $order->getId())->get(['id']);
        if ($attendees->isEmpty()) {
            throw ValidationException::withMessages([
                'order' => __('Attendees must be provided before checkout can continue.'),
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
                                        ->orWhere('orders.refund_status', '!=', 'REFUNDED');
                                });
                        });
                })
                ->distinct()
                ->get([
                    'attendee_ferry_bookings.attendee_id',
                    'event_ferry_sailings.price',
                ]);
            if ($activeBookings->contains(fn ($booking) => (float) $booking->price > 0)) {
                throw ValidationException::withMessages([
                    'ferry_sailings' => __('Paid ferry sailings are not supported in checkout yet'),
                ]);
            }
            $bookedAttendees = $activeBookings->pluck('attendee_id')->map(fn ($id) => (int) $id)->all();
            $expectedAttendees = $attendees->pluck('id')->map(fn ($id) => (int) $id)->all();
            sort($bookedAttendees);
            sort($expectedAttendees);
            if ($bookedAttendees !== $expectedAttendees) {
                throw ValidationException::withMessages([
                    'ferry_sailings' => __('Every attendee must have an active ferry booking for each required direction.'),
                ]);
            }
        }

        if (! $rulesEnabled) {
            return;
        }
        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $order->getId())->first();
        $requiredRuleIds = $this->applicableRuleIds($order->getEventId(), $attendees->count());
        $agreedRuleIds = $agreement
            ? array_values(array_unique(json_decode((string) $agreement->agreed_rule_ids, true) ?? []))
            : [];
        $agreedRuleIds = array_map('intval', $agreedRuleIds);
        sort($requiredRuleIds);
        sort($agreedRuleIds);

        if (
            ! $agreement
            || (int) $agreement->rules_version !== (int) $settings->rules_version
            || $requiredRuleIds !== $agreedRuleIds
            || mb_strtolower(trim($agreement->confirmation_phrase)) !== mb_strtolower(trim($settings->confirmation_phrase))
        ) {
            throw ValidationException::withMessages([
                'community_rules' => __('Please acknowledge all required community rules and enter the confirmation phrase.'),
            ]);
        }
    }

    public function releaseInactiveBookings(): void
    {
        DB::table('attendee_ferry_bookings')
            ->whereIn('status', self::BOOKING_ACTIVE)
            ->whereIn('order_id', DB::table('orders')->select('id')->where(function ($query) {
                $query->whereIn('status', ['CANCELLED', 'ABANDONED'])
                    ->orWhere('refund_status', 'REFUNDED')
                    ->orWhere(function ($reserved) {
                        $reserved->where('status', 'RESERVED')
                            ->where(function ($expired) {
                                $expired->whereNull('reserved_until')
                                    ->orWhere('reserved_until', '<=', now());
                            });
                    });
            }))
            ->update([
                'status' => 'RELEASED',
                'updated_at' => now(),
            ]);
    }

    private function saveCommunityRuleAgreement(OrderDomainObject $order, ?array $input, int $attendeeCount): void
    {
        $settings = DB::table('event_community_rule_settings')->where('event_id', $order->getEventId())->first();
        if (! filter_var($settings?->is_enabled ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $phrase = trim((string) ($input['confirmation_phrase'] ?? ''));
        $ruleIds = array_values(array_unique(array_map('intval', $input['agreed_rule_ids'] ?? [])));
        $requiredRuleIds = $this->applicableRuleIds($order->getEventId(), $attendeeCount);
        $sortedRuleIds = $ruleIds;
        sort($sortedRuleIds);
        $sortedRequiredRuleIds = $requiredRuleIds;
        sort($sortedRequiredRuleIds);

        if (
            $sortedRuleIds !== $sortedRequiredRuleIds
            || mb_strtolower($phrase) !== mb_strtolower(trim($settings->confirmation_phrase))
        ) {
            throw ValidationException::withMessages([
                'community_rules' => __('Please acknowledge all required community rules and enter the confirmation phrase.'),
            ]);
        }

        DB::table('order_community_rule_agreements')->updateOrInsert(
            ['order_id' => $order->getId()],
            [
                'event_id' => $order->getEventId(),
                'rules_version' => $settings->rules_version,
                'confirmation_phrase' => $phrase,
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

    private function applicableRuleIds(int $eventId, int $attendeeCount): array
    {
        return DB::table('event_community_rules')
            ->where('event_id', $eventId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->when($attendeeCount < 2, fn ($query) => $query->where('is_group_only', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function visibleSailings(int $eventId, ?string $direction = null): Collection
    {
        return DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.event_id', $eventId)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->whereNull('event_ferry_piers.deleted_at')
            ->where('event_ferry_sailings.is_hidden', false)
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
                'event_ferry_sailings.description',
                'event_ferry_piers.name as departure_pier_name',
                'event_ferry_piers.colour as departure_pier_colour',
                'event_ferry_piers.symbol as departure_pier_symbol',
                'event_ferry_piers.is_tbc as departure_pier_is_tbc',
                'event_ferry_piers.short_description as departure_pier_short_description',
            ]);
    }

    private function remainingSeats(object $sailing): int
    {
        $booked = DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->where('attendee_ferry_bookings.ferry_sailing_id', $sailing->id)
            ->whereIn('attendee_ferry_bookings.status', self::BOOKING_ACTIVE)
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
                                    ->orWhere('orders.refund_status', '!=', 'REFUNDED');
                            });
                    });
            })
            ->count();

        return max(0, (int) $sailing->capacity - (int) $sailing->staff_hold - $booked);
    }
}
