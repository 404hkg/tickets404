<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Jobs\Ferry\RefundCancelledProvisionalFerryJob;
use HiEvents\Mail\Ferry\ProvisionalFerrySailingMail;
use HiEvents\Mail\Ferry\ProvisionalManualRefundAlertMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\GroupRefundOrderHandler;
use HiEvents\Services\Domain\Order\RefundProcessingFeeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProvisionalFerrySailingService
{
    public function __construct(
        private readonly FerryWaitlistService $waitlist,
        private readonly EventRepositoryInterface $events,
        private readonly GroupRefundOrderHandler $refunds,
        private readonly OrderRepositoryInterface $orders,
        private readonly RefundProcessingFeeService $processingFees,
    ) {}

    public function processPaidOrder(int $orderId): void
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['status', 'payment_status']);
        if ($order === null || $order->status !== 'COMPLETED'
            || ! in_array($order->payment_status, ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'], true)) {
            return;
        }
        $sailings = DB::table('event_ferry_sailings')
            ->join('events', 'events.id', '=', 'event_ferry_sailings.event_id')
            ->join('attendee_ferry_bookings', 'attendee_ferry_bookings.provisional_sailing_id', '=', 'event_ferry_sailings.id')
            ->where('attendee_ferry_bookings.order_id', $orderId)
            ->whereIn('attendee_ferry_bookings.status', ['RESERVED', 'CONFIRMED'])
            ->get([
                'event_ferry_sailings.id',
                'event_ferry_sailings.event_id',
                'events.timezone',
                'attendee_ferry_bookings.provisional_paid_at',
            ]);

        foreach ($sailings as $sailing) {
            if ($sailing->provisional_paid_at === null) {
                DB::table('attendee_ferry_bookings')
                    ->where('order_id', $orderId)
                    ->where('provisional_sailing_id', $sailing->id)
                    ->whereNull('provisional_paid_at')
                    ->update([
                        'provisional_paid_at' => Carbon::now($sailing->timezone ?: 'UTC')->toDateTimeString(),
                        'updated_at' => now(),
                    ]);
            }
            $this->confirmIfReady((int) $sailing->event_id, (int) $sailing->id);
        }
    }

    public function confirmIfReady(int $eventId, int $sailingId, bool $override = false): bool
    {
        return DB::transaction(function () use ($eventId, $sailingId, $override) {
            $event = DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $sailing = DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('id', $sailingId)
                ->whereNull('deleted_at')->lockForUpdate()->first() ?? abort(404);
            if (FerryDeparture::hasDeparted($sailing, $event->timezone ?: 'UTC')) {
                if ($override) {
                    throw ValidationException::withMessages([
                        'sailing_id' => __('A departed ferry sailing cannot be confirmed.'),
                    ]);
                }

                return false;
            }
            if ($sailing->confirmation_status !== 'PROVISIONAL') {
                if ($sailing->confirmation_status === 'CONFIRMED') {
                    $this->movePaidOptIns($eventId, $sailing);
                }

                return $sailing->confirmation_status === 'CONFIRMED';
            }
            if (! $override && $this->paidOptInCount($sailingId) < (int) $sailing->min_passengers) {
                return false;
            }

            DB::table('event_ferry_sailings')->where('id', $sailingId)->update([
                'confirmation_status' => 'CONFIRMED',
                'updated_at' => now(),
            ]);
            $this->movePaidOptIns($eventId, $sailing);

            return true;
        });
    }

    public function cancel(int $eventId, int $sailingId, bool $deadlineEvaluation = false): void
    {
        DB::transaction(function () use ($eventId, $sailingId, $deadlineEvaluation) {
            $event = DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $sailing = DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('id', $sailingId)
                ->whereNull('deleted_at')->lockForUpdate()->first() ?? abort(404);
            if (! $deadlineEvaluation && FerryDeparture::hasDeparted($sailing, $event->timezone ?: 'UTC')) {
                throw ValidationException::withMessages([
                    'sailing_id' => __('A departed ferry sailing cannot be cancelled.'),
                ]);
            }
            if ($sailing->confirmation_status !== 'PROVISIONAL') {
                return;
            }
            DB::table('event_ferry_sailings')->where('id', $sailingId)->update([
                'confirmation_status' => 'CANCELLED_NOT_MET',
                'updated_at' => now(),
            ]);
            $notices = [];
            $automaticRefunds = [];
            foreach ($this->eligibleOptIns($sailingId, paidOnly: false) as $booking) {
                $refundChoice = filter_var($booking->refund_if_not_running, FILTER_VALIDATE_BOOLEAN);
                DB::table('ferry_provisional_action_tokens')->where('booking_id', $booking->id)
                    ->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
                DB::table('attendee_ferry_bookings')->where('id', $booking->id)->update([
                    'provisional_sailing_id' => null,
                    'provisional_paid_at' => null,
                    'status' => $refundChoice ? 'RELEASED' : $booking->status,
                    'updated_at' => now(),
                ]);
                $deadline = $this->refundDeadline($eventId, $sailing, $booking);
                $urls = $refundChoice ? [] : [
                    'CHANGE_SAILING' => $this->issueToken($eventId, $sailingId, $booking, 'CHANGE_SAILING', $deadline),
                ];
                if ($booking->order_status === 'COMPLETED'
                    && in_array($booking->payment_status, ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'], true)
                    && (! $refundChoice || (
                        (float) $booking->total_gross > (float) $booking->total_refunded
                        && ((float) $booking->price > 0 || DB::table('order_items')->where('order_id', $booking->order_id)
                            ->where('product_price_id', $booking->product_price_id)->where('total_gross', '>', 0)->exists())
                    ))) {
                    $url = $this->issueToken($eventId, $sailingId, $booking, 'REQUEST_REFUND', $deadline);
                    if ($refundChoice) {
                        $tokenId = DB::table('ferry_provisional_action_tokens')
                            ->where('token_hash', hash('sha256', basename($url)))->value('id');
                        $automaticRefunds[$booking->order_id] = min(
                            $automaticRefunds[$booking->order_id] ?? (int) $tokenId,
                            (int) $tokenId,
                        );

                        continue;
                    }
                    $urls['REQUEST_REFUND'] = $url;
                }
                $notices[] = ['booking' => $booking, 'urls' => $urls, 'deadline' => $deadline];
            }
            foreach ($automaticRefunds as $tokenId) {
                RefundCancelledProvisionalFerryJob::dispatch($tokenId)->afterCommit();
            }
            $this->sendNotices($eventId, $sailing, 'CANCELLED', $notices);
        });
    }

    public function evaluateDeadlines(): void
    {
        $sailings = DB::table('event_ferry_sailings')
            ->join('events', 'events.id', '=', 'event_ferry_sailings.event_id')
            ->where('event_ferry_sailings.confirmation_status', 'PROVISIONAL')
            ->whereNotNull('event_ferry_sailings.confirmation_deadline_at')
            ->whereNull('event_ferry_sailings.deleted_at')
            ->get([
                'event_ferry_sailings.event_id',
                'event_ferry_sailings.id',
                'event_ferry_sailings.min_passengers',
                'event_ferry_sailings.confirmation_deadline_at',
                'event_ferry_sailings.departs_at',
                'events.timezone',
            ]);
        foreach ($sailings as $sailing) {
            if (! Carbon::parse($sailing->confirmation_deadline_at, $sailing->timezone ?: 'UTC')->isPast()) {
                continue;
            }
            if (FerryDeparture::hasDeparted($sailing, $sailing->timezone ?: 'UTC')) {
                $this->cancel((int) $sailing->event_id, (int) $sailing->id, deadlineEvaluation: true);

                continue;
            }
            if ($this->paidOptInCount((int) $sailing->id) >= (int) $sailing->min_passengers) {
                $this->confirmIfReady((int) $sailing->event_id, (int) $sailing->id);
            } else {
                $this->cancel((int) $sailing->event_id, (int) $sailing->id, deadlineEvaluation: true);
            }
        }
    }

    public function paidOptInCount(int $sailingId): int
    {
        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.provisional_sailing_id')
            ->where('attendee_ferry_bookings.provisional_sailing_id', $sailingId)
            ->whereIn('attendee_ferry_bookings.status', ['RESERVED', 'CONFIRMED'])
            ->whereNotNull('attendee_ferry_bookings.provisional_paid_at')
            ->whereColumn('attendee_ferry_bookings.provisional_paid_at', '<=', 'event_ferry_sailings.confirmation_deadline_at')
            ->where('orders.status', 'COMPLETED')
            ->whereIn('orders.payment_status', ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'])
            ->where(fn ($query) => $query->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED'))
            ->where('attendees.status', 'ACTIVE')
            ->count();
    }

    public function actionPage(string $plainToken): array
    {
        $token = DB::table('ferry_provisional_action_tokens')
            ->where('token_hash', hash('sha256', $plainToken))->first();
        abort_if($token === null || $token->used_at !== null || now()->greaterThan($token->expires_at), 404);
        $booking = DB::table('attendee_ferry_bookings')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
            ->where('attendee_ferry_bookings.id', $token->booking_id)
            ->first([
                'attendee_ferry_bookings.direction',
                'attendee_ferry_bookings.ferry_sailing_id',
                'attendee_ferry_bookings.backup_sailing_id',
                'attendee_ferry_bookings.attendee_id',
                'event_ferry_sailings.event_id',
            ]);
        abort_if($booking === null || (int) $booking->attendee_id !== (int) $token->attendee_id, 404);
        $targets = $token->action === 'CHANGE_SAILING'
            ? DB::table('event_ferry_sailings')
                ->join('events', 'events.id', '=', 'event_ferry_sailings.event_id')
                ->where('event_ferry_sailings.event_id', $booking->event_id)
                ->where('event_ferry_sailings.direction', $booking->direction)
                ->where('event_ferry_sailings.confirmation_status', 'CONFIRMED')
                ->whereNull('event_ferry_sailings.deleted_at')
                ->where('event_ferry_sailings.is_hidden', false)
                ->orderBy('event_ferry_sailings.departs_at')
                ->get(['event_ferry_sailings.id', 'event_ferry_sailings.departs_at', 'event_ferry_sailings.capacity', 'event_ferry_sailings.staff_hold', 'event_ferry_sailings.change_cutoff_hours', 'event_ferry_sailings.manifest_locked', 'events.timezone', 'events.ferry_change_cutoff_hours'])
                ->filter(fn ($target) => ! FerryDeparture::isClosedToChanges($target, $target)
                    && $this->waitlist->availableSeats((int) $booking->event_id, (int) $target->id) > 0)
                ->values()
            : collect();

        return [
            'token' => $plainToken,
            'action' => $token->action,
            'targets' => $targets,
            'timezone' => DB::table('events')->where('id', $booking->event_id)->value('timezone') ?: 'UTC',
            'refund_deadline_at' => $token->refund_deadline_at,
        ];
    }

    public function performAction(string $plainToken, ?int $targetSailingId = null): void
    {
        $hash = hash('sha256', $plainToken);
        $token = DB::table('ferry_provisional_action_tokens')->where('token_hash', $hash)->first();
        abort_if($token === null || $token->used_at !== null || now()->greaterThan($token->expires_at), 404);
        if ($token->action === 'REQUEST_REFUND') {
            DB::transaction(function () use ($token) {
                $lockedToken = $this->lockActionToken($token);
                abort_if($lockedToken === null || $lockedToken->used_at !== null, 404);
                $this->assertTokenAttendee($lockedToken);
                $this->requestRefund($lockedToken);
                DB::table('ferry_provisional_action_tokens')->where('id', $lockedToken->id)
                    ->update(['used_at' => now(), 'updated_at' => now()]);
            });

            return;
        }

        DB::transaction(function () use ($token, $targetSailingId) {
            $lockedToken = $this->lockActionToken($token);
            abort_if($lockedToken === null, 404);
            abort_if($lockedToken->used_at !== null || now()->greaterThan($lockedToken->expires_at), 404);
            $booking = $this->assertTokenAttendee($lockedToken);
            $targetId = $lockedToken->action === 'KEEP_BACKUP' ? $booking->backup_sailing_id : $targetSailingId;
            abort_if($targetId === null, 422);
            $target = DB::table('event_ferry_sailings')->where('event_id', $lockedToken->event_id)
                ->where('id', $targetId)->where('direction', $booking->direction)
                ->where('confirmation_status', 'CONFIRMED')->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($target === null || FerryDeparture::isClosedToChanges($target, DB::table('events')->where('id', $lockedToken->event_id)->first()), 422);
            if ($lockedToken->action === 'KEEP_BACKUP' && $this->waitlist->availableSeats($lockedToken->event_id, (int) $targetId) < 1
                && now()->greaterThan(Carbon::parse($lockedToken->created_at)->addHours(2))) {
                abort(409);
            }
            if ($lockedToken->action === 'CHANGE_SAILING' && $this->waitlist->availableSeats($lockedToken->event_id, (int) $targetId) < 1) {
                abort(409);
            }
            $oldSailingId = (int) $booking->ferry_sailing_id;
            DB::table('attendee_ferry_bookings')->where('id', $booking->id)->update([
                'ferry_sailing_id' => $targetId,
                'backup_sailing_id' => null,
                'status' => 'CONFIRMED',
                'updated_at' => now(),
            ]);
            DB::table('ferry_provisional_action_tokens')->where('booking_id', $lockedToken->booking_id)
                ->whereNull('used_at')->update([
                    'used_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::afterCommit(function () use ($lockedToken, $oldSailingId, $targetId) {
                $this->waitlist->processAvailableSeats((int) $lockedToken->event_id, $oldSailingId);
                $this->waitlist->processAvailableSeats((int) $lockedToken->event_id, (int) $targetId);
            });
        });
    }

    public function processAutomaticRefund(int $tokenId): void
    {
        $token = DB::table('ferry_provisional_action_tokens')->where('id', $tokenId)->first();
        if ($token === null || $token->used_at !== null) {
            return;
        }
        $tokens = DB::transaction(function () use ($token) {
            $lockedToken = $this->lockActionToken($token);
            if ($lockedToken === null || $lockedToken->used_at !== null) {
                return [];
            }
            $this->assertTokenAttendee($lockedToken);
            $refundTokens = $this->automaticRefundTokens($lockedToken);
            if ($refundTokens->isEmpty() || (int) $refundTokens->first()->id !== (int) $lockedToken->id) {
                return [];
            }
            $this->requestRefund($lockedToken, $refundTokens->all());

            return $refundTokens->pluck('id')->all();
        });
        if ($tokens !== []) {
            $this->finishAutomaticRefund($tokenId, true);
        }
    }

    public function finishAutomaticRefund(int $tokenId, bool $submitted): void
    {
        DB::transaction(function () use ($tokenId, $submitted) {
            $token = DB::table('ferry_provisional_action_tokens')->where('id', $tokenId)->first();
            if ($token === null || $token->used_at !== null) {
                return;
            }
            $token = $this->lockActionToken($token);
            if ($token === null || $token->used_at !== null) {
                return;
            }
            $booking = DB::table('attendee_ferry_bookings')
                ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
                ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
                ->where('attendee_ferry_bookings.id', $token->booking_id)
                ->first(['attendee_ferry_bookings.*', 'attendees.email as attendee_email', 'orders.email as order_email']);
            $sailing = DB::table('event_ferry_sailings')->where('id', $token->provisional_sailing_id)->first();
            if ($booking === null || $sailing === null || (int) $booking->attendee_id !== (int) $token->attendee_id) {
                DB::table('ferry_provisional_action_tokens')->where('id', $tokenId)
                    ->update(['used_at' => now(), 'updated_at' => now()]);

                return;
            }
            $tokens = $this->automaticRefundTokens($token);
            $tokenIds = $tokens->pluck('id')->all() ?: [$tokenId];
            DB::table('ferry_provisional_action_tokens')->whereIn('id', $tokenIds)
                ->update(['used_at' => now(), 'updated_at' => now()]);
            $notices = $tokens->map(fn (object $refundToken) => $this->automaticRefundNotice($refundToken))->all();
            $this->sendNotices(
                (int) $token->event_id,
                $sailing,
                $submitted ? 'REFUND_SUBMITTED' : 'REFUND_FAILED',
                array_values(array_filter($notices)),
            );
        });
    }

    private function automaticRefundTokens(object $token)
    {
        $orderId = DB::table('attendee_ferry_bookings')
            ->where('id', $token->booking_id)->value('order_id');
        if ($orderId === null) {
            return collect();
        }

        return DB::table('ferry_provisional_action_tokens')
            ->join('attendee_ferry_bookings', 'attendee_ferry_bookings.id', '=', 'ferry_provisional_action_tokens.booking_id')
            ->where('ferry_provisional_action_tokens.event_id', $token->event_id)
            ->where('ferry_provisional_action_tokens.provisional_sailing_id', $token->provisional_sailing_id)
            ->where('ferry_provisional_action_tokens.action', 'REQUEST_REFUND')
            ->whereNull('ferry_provisional_action_tokens.used_at')
            ->where('attendee_ferry_bookings.order_id', $orderId)
            ->where('attendee_ferry_bookings.status', 'RELEASED')
            ->where('attendee_ferry_bookings.refund_if_not_running', true)
            ->orderBy('ferry_provisional_action_tokens.id')
            ->lockForUpdate()
            ->get([
                'ferry_provisional_action_tokens.id',
                'ferry_provisional_action_tokens.event_id',
                'ferry_provisional_action_tokens.booking_id',
                'ferry_provisional_action_tokens.attendee_id',
                'ferry_provisional_action_tokens.provisional_sailing_id',
                'ferry_provisional_action_tokens.request_id',
                'ferry_provisional_action_tokens.include_processing_fee',
            ]);
    }

    private function automaticRefundNotice(object $token): ?array
    {
        $booking = DB::table('attendee_ferry_bookings')
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->where('attendee_ferry_bookings.id', $token->booking_id)
            ->first(['attendee_ferry_bookings.*', 'attendees.email as attendee_email', 'orders.email as order_email']);
        if ($booking === null || (int) $booking->attendee_id !== (int) $token->attendee_id) {
            return null;
        }

        return ['booking' => $booking, 'urls' => [], 'deadline' => null];
    }

    private function eligibleOptIns(int $sailingId, bool $paidOnly = true)
    {
        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->where('attendee_ferry_bookings.provisional_sailing_id', $sailingId)
            ->whereIn('attendee_ferry_bookings.status', ['RESERVED', 'CONFIRMED'])
            ->whereIn('orders.status', ['RESERVED', 'AWAITING_OFFLINE_PAYMENT', 'COMPLETED'])
            ->where(fn ($query) => $query->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED'))
            ->where('attendees.status', 'ACTIVE')
            ->when($paidOnly, fn ($query) => $query->where('orders.status', 'COMPLETED')
                ->whereIn('orders.payment_status', ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'])
                ->where(fn ($refund) => $refund->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED')))
            ->get([
                'attendee_ferry_bookings.*',
                'attendees.first_name',
                'attendees.last_name',
                'attendees.email as attendee_email',
                'attendees.product_price_id',
                'orders.email as order_email',
                'orders.status as order_status',
                'orders.payment_status',
                'orders.total_gross',
                'orders.total_refunded',
            ]);
    }

    private function movePaidOptIns(int $eventId, object $sailing): void
    {
        $bookings = $this->eligibleOptIns((int) $sailing->id);
        $notices = [];
        foreach ($bookings as $booking) {
            DB::table('attendee_ferry_bookings')->where('id', $booking->id)->update([
                'ferry_sailing_id' => $sailing->id,
                'provisional_sailing_id' => null,
                'provisional_paid_at' => null,
                'status' => 'CONFIRMED',
                'updated_at' => now(),
            ]);
            $urls = $booking->backup_sailing_id === null ? [] : [
                'KEEP_BACKUP' => $this->issueToken($eventId, (int) $sailing->id, $booking, 'KEEP_BACKUP', null),
            ];
            $notices[] = ['booking' => $booking, 'urls' => $urls, 'deadline' => null];
        }
        $this->sendNotices($eventId, $sailing, 'CONFIRMED', $notices);
        DB::afterCommit(function () use ($eventId, $bookings) {
            foreach ($bookings->pluck('backup_sailing_id')->filter()->unique() as $backupId) {
                $this->waitlist->processAvailableSeats($eventId, (int) $backupId);
            }
        });
    }

    private function refundDeadline(int $eventId, object $cancelledSailing, object $booking): Carbon
    {
        $event = DB::table('events')->where('id', $eventId)->first(['ferry_refund_window_hours', 'timezone']);
        $window = $cancelledSailing->refund_window_hours ?? $event->ferry_refund_window_hours ?? 72;
        $deadline = now()->addHours((int) $window);
        $occurrences = DB::table('event_occurrences')->where('event_id', $eventId)->whereNull('deleted_at')
            ->orderBy('start_date')->get(['start_date']);
        $cap = $occurrences->count() > 1
        ? ($booking->backup_sailing_id === null
            ? $cancelledSailing->departs_at
            : DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('id', $booking->backup_sailing_id)->value('departs_at'))
        : $occurrences->first()?->start_date;
        if ($cap !== null) {
            $capTimezone = $occurrences->count() > 1 ? ($event->timezone ?: 'UTC') : 'UTC';
            $capAt = Carbon::parse($cap, $capTimezone);
            if ($capAt->lessThan($deadline)) {
                $deadline = $capAt;
            }
        }

        return $deadline->setTimezone('UTC');
    }

    private function issueToken(
        int $eventId,
        int $provisionalSailingId,
        object $booking,
        string $action,
        ?Carbon $refundDeadline,
    ): string {
        $token = Str::random(64);
        $backupDeparture = $action === 'KEEP_BACKUP' && $booking->backup_sailing_id !== null
            ? DB::table('event_ferry_sailings')
                ->join('events', 'events.id', '=', 'event_ferry_sailings.event_id')
                ->where('event_ferry_sailings.event_id', $eventId)
                ->where('event_ferry_sailings.id', $booking->backup_sailing_id)
                ->first(['event_ferry_sailings.departs_at', 'events.timezone'])
            : null;
        DB::table('ferry_provisional_action_tokens')->insert([
            'event_id' => $eventId,
            'booking_id' => $booking->id,
            'attendee_id' => $booking->attendee_id,
            'provisional_sailing_id' => $provisionalSailingId,
            'action' => $action,
            'token_hash' => hash('sha256', $token),
            'request_id' => (string) Str::uuid(),
            'include_processing_fee' => (bool) DB::table('event_ferry_sailings')
                ->where('event_id', $eventId)->where('id', $provisionalSailingId)->value('include_processing_fee_on_refund'),
            'expires_at' => $action === 'KEEP_BACKUP'
                ? ($backupDeparture === null
                    ? now()->addHours(48)
                    : Carbon::parse($backupDeparture->departs_at, $backupDeparture->timezone ?: 'UTC')->setTimezone('UTC'))
                : ($refundDeadline ?? now()->addHours(48)),
            'refund_deadline_at' => $refundDeadline,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return url('/api/public/ferry/provisional/'.$token);
    }

    private function requestRefund(object $token, ?array $refundTokens = null): void
    {
        abort_if($token->refund_deadline_at === null || now()->greaterThan($token->refund_deadline_at), 410);
        $refundTokens ??= [$token];
        $bookings = DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->whereIn('attendee_ferry_bookings.id', array_map(fn (object $item) => $item->booking_id, $refundTokens))
            ->get([
                'attendee_ferry_bookings.order_id',
                'attendee_ferry_bookings.attendee_id',
                'attendee_ferry_bookings.id as booking_id',
                'attendee_ferry_bookings.event_id',
                'attendee_ferry_bookings.price as ferry_price',
                'attendee_ferry_bookings.refund_if_not_running',
                'attendees.product_price_id',
                'orders.first_name as order_first_name',
                'orders.last_name as order_last_name',
                'orders.email as order_email',
                'orders.public_id as order_public_id',
                'orders.total_gross',
                'orders.total_refunded',
                'orders.currency',
                'orders.status',
                'orders.payment_status',
                'orders.payment_provider',
            ])->keyBy('booking_id');
        $booking = $bookings->get($token->booking_id);
        abort_if($booking === null || (int) $booking->attendee_id !== (int) $token->attendee_id
            || $booking->status !== 'COMPLETED'
            || ! in_array($booking->payment_status, ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'], true), 409);
        foreach ($refundTokens as $refundToken) {
            $groupBooking = $bookings->get($refundToken->booking_id);
            abort_if($groupBooking === null || (int) $groupBooking->attendee_id !== (int) $refundToken->attendee_id
                || (int) $groupBooking->order_id !== (int) $booking->order_id
                || $groupBooking->status !== 'COMPLETED'
                || ! in_array($groupBooking->payment_status, ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'], true), 409);
        }
        $existingRequest = DB::table('order_refund_requests')->where('order_id', $booking->order_id)
            ->where('request_id', $token->request_id)->first();
        if ($existingRequest !== null) {
            $this->refunds->execute((int) $booking->event_id, (int) $booking->order_id, [
                'request_id' => $token->request_id,
            ]);

            return;
        }
        $items = DB::table('order_items')->where('order_id', $booking->order_id)->get();
        $order = $this->orders->findById((int) $booking->order_id);
        $amounts = [];
        foreach ($refundTokens as $refundToken) {
            $amounts[] = $this->automaticRefundAmount(
                $bookings->get($refundToken->booking_id),
                $refundToken,
                $items,
                $order,
            );
        }
        $amount = round(array_sum($amounts), 2);
        abort_if($amount <= 0, 409);
        $attendeeIds = array_map(fn (object $refundToken) => (int) $refundToken->attendee_id, $refundTokens);
        $includeFee = (bool) $token->include_processing_fee;
        $this->refunds->handle((int) $booking->event_id, (int) $booking->order_id, [
            'request_id' => $token->request_id,
            'refund_type' => 'PARTIAL',
            'ticket_action' => 'VOID_SELECTED',
            'attendee_ids' => $attendeeIds,
            'amount' => number_format($amount, 2, '.', ''),
            'notify_buyer' => ! filter_var($booking->refund_if_not_running, FILTER_VALIDATE_BOOLEAN)
                && $booking->payment_provider !== 'OFFLINE',
            'include_processing_fee' => $includeFee,
            'manual_payout' => $booking->payment_provider === 'OFFLINE',
        ]);
        if ($booking->payment_provider === 'OFFLINE') {
            $event = $this->events
                ->loadRelation(new Relationship(EventSettingDomainObject::class))
                ->loadRelation(new Relationship(OrganizerDomainObject::class, name: 'organizer'))
                ->findById((int) $booking->event_id);
            Mail::to($event->getOrganizer()->getEmail())->queue(new ProvisionalManualRefundAlertMail(
                event: $event,
                eventSettings: $event->getEventSettings(),
                amount: number_format($amount, 2, '.', ''),
                currency: $booking->currency,
                buyerName: trim($booking->order_first_name.' '.$booking->order_last_name),
                buyerEmail: $booking->order_email,
                orderNumber: $booking->order_public_id,
                orderUrl: rtrim((string) config('app.frontend_url'), '/').sprintf(
                    (string) config('app.frontend_urls.organizer_order_summary'),
                    $booking->event_id,
                    $booking->order_id,
                ),
            ));
        }
    }

    private function automaticRefundAmount(object $booking, object $token, $items, $order): float
    {
        $item = $items->firstWhere('product_price_id', $booking->product_price_id);
        abort_if($item === null || (int) $item->quantity < 1, 409);
        $itemGrossMinor = (int) round((float) $item->total_gross * 100);
        $quantity = (int) $item->quantity;
        $attendeeIds = DB::table('attendees')->where('order_id', $booking->order_id)
            ->where('product_price_id', $booking->product_price_id)->orderBy('id')->pluck('id')->all();
        $position = array_search((int) $booking->attendee_id, array_map('intval', $attendeeIds), true);
        abort_if($position === false, 409);
        $grossMinor = intdiv($itemGrossMinor, $quantity) + ($position < $itemGrossMinor % $quantity ? 1 : 0);
        $feeMinor = 0;
        if ((bool) $token->include_processing_fee) {
            $feeMinor = $this->allocatedFeeMinor(
                $items,
                (int) round($this->processingFees->forOrder($order) * 100),
                (int) $item->id,
            );
            $feeMinor = intdiv($feeMinor, $quantity) + ($position < $feeMinor % $quantity ? 1 : 0);
        }
        $available = max(0, round((float) $booking->total_gross - (float) $booking->total_refunded, 2));

        return min($available, ($grossMinor + $feeMinor) / 100
            + (filter_var($booking->refund_if_not_running, FILTER_VALIDATE_BOOLEAN) ? (float) $booking->ferry_price : 0));
    }

    private function lockActionToken(object $token): ?object
    {
        $booking = DB::table('attendee_ferry_bookings')->where('id', $token->booking_id)->first();
        if ($booking === null) {
            return null;
        }

        DB::table('events')->where('id', $token->event_id)->lockForUpdate()->first();
        DB::table('orders')->where('id', $booking->order_id)->lockForUpdate()->first();
        DB::table('attendee_ferry_bookings')->where('id', $token->booking_id)->lockForUpdate()->first();

        return DB::table('ferry_provisional_action_tokens')->where('id', $token->id)->lockForUpdate()->first();
    }

    private function assertTokenAttendee(object $token): object
    {
        $booking = DB::table('attendee_ferry_bookings')->where('id', $token->booking_id)->first();
        abort_if($booking === null || (int) $booking->attendee_id !== (int) $token->attendee_id, 404);

        return $booking;
    }

    private function allocatedFeeMinor(object $items, int $feeMinor, int $targetItemId): int
    {
        $weights = $items->mapWithKeys(fn ($item) => [
            (int) $item->id => max(0, (int) round((float) $item->total_gross * 100)),
        ])->all();
        $totalWeight = array_sum($weights);
        if ($totalWeight < 1) {
            return 0;
        }
        $shares = [];
        $remainders = [];
        foreach ($weights as $id => $weight) {
            $product = $feeMinor * $weight;
            $shares[$id] = intdiv($product, $totalWeight);
            $remainders[$id] = $product % $totalWeight;
        }
        $left = $feeMinor - array_sum($shares);
        $ids = array_keys($weights);
        usort($ids, fn ($leftId, $rightId) => $remainders[$rightId] <=> $remainders[$leftId] ?: $leftId <=> $rightId);
        foreach (array_slice($ids, 0, $left) as $id) {
            $shares[$id]++;
        }

        return $shares[$targetItemId] ?? 0;
    }

    private function sendNotices(
        int $eventId,
        object $provisionalSailing,
        string $type,
        array $notices,
    ): void {
        if ($notices === []) {
            return;
        }
        $recipients = [];
        foreach ($notices as $notice) {
            $booking = $notice['booking'];
            $email = trim($booking->attendee_email ?? '') ?: trim($booking->order_email ?? '');
            if ($email === '') {
                continue;
            }
            $key = mb_strtolower($email);
            $recipients[$key] ??= ['email' => $email, 'updates' => []];
            $recipients[$key]['updates'][] = [
                'backup' => $booking->backup_sailing_id === null ? null : DB::table('event_ferry_sailings')
                    ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
                    ->where('event_ferry_sailings.event_id', $booking->event_id)
                    ->where('event_ferry_sailings.id', $booking->backup_sailing_id)
                    ->first([
                        'event_ferry_sailings.direction',
                        'event_ferry_sailings.departs_at',
                        'event_ferry_piers.name as pier_name',
                    ]),
                'actionUrls' => $notice['urls'],
                'refundDeadline' => $notice['deadline']?->toIso8601String(),
            ];
        }
        if ($recipients === []) {
            return;
        }
        $event = $this->events->loadRelation(new Relationship(EventSettingDomainObject::class))->findById($eventId);
        $sailingDetails = DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.id', $provisionalSailing->id)
            ->first([
                'event_ferry_sailings.direction',
                'event_ferry_sailings.departs_at',
                'event_ferry_piers.name as pier_name',
            ]);
        foreach ($recipients as $recipient) {
            DB::afterCommit(fn () => Mail::to($recipient['email'])->queue(new ProvisionalFerrySailingMail(
                event: $event,
                eventSettings: $event->getEventSettings(),
                type: $type,
                sailing: $provisionalSailing,
                updates: $recipient['updates'],
                sailingDetails: (array) $sailingDetails,
            )));
        }
    }
}
