<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Jobs\Ferry\RefundCancelledProvisionalFerryJob;
use HiEvents\Mail\Ferry\FerryWaitlistMail;
use HiEvents\Mail\Ferry\ProvisionalFerrySailingMail;
use HiEvents\Mail\Ferry\ProvisionalManualRefundAlertMail;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Ferry\FerryBookingHandler;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use HiEvents\Services\Application\Handlers\Order\DTO\CompleteOrderProductDataDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\CreatedProductDataDTO;
use HiEvents\Services\Application\Handlers\Order\GroupRefundOrderHandler;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsCancellationService;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryService;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use HiEvents\Services\Domain\Order\MarkOfflineOrderRefundedService;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryCheckoutTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private int $occurrenceId;

    private int $productId;

    private int $priceId;

    private int $orderId;

    private int $attendeeId;

    private int $sailingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $this->occurrenceId = $this->insertOccurrence();
        $this->productId = $this->insertProduct(ProductType::TICKET->name);
        $this->priceId = $this->insertPrice($this->productId, null);
        $this->orderId = $this->insertOrder(OrderStatus::RESERVED->name, now()->addMinutes(15));
        $this->insertOrderItem($this->orderId, $this->productId, $this->priceId, $this->occurrenceId, 1);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $this->attendeeId = (int) DB::table('attendees')->where('order_id', $this->orderId)->value('id');
        $this->sailingId = $this->createSailing(capacity: 3);
    }

    public function test_missing_ferry_sailings_are_rejected(): void
    {
        try {
            $this->saveRequirements([]);
            $this->fail('Expected missing sailing validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }

    }

    public function test_ferry_change_settings_persist_and_omitted_values_are_preserved(): void
    {
        $handler = app(FerryHandler::class);
        $this->assertSame(2, $handler->changeCutoff($this->eventId));
        $this->assertSame(2, $handler->saveRefundWindow($this->eventId, ['refund_window_hours' => 24])['ferry_change_cutoff_hours']);
        $settings = $handler->saveRefundWindow($this->eventId, ['ferry_change_cutoff_hours' => 6]);
        $this->assertSame(24, $settings['refund_window_hours']);
        $this->assertSame(6, $settings['ferry_change_cutoff_hours']);

        $sailing = $handler->sailing($this->eventId, $this->sailingId);
        $this->assertNull($sailing['change_cutoff_hours']);
        $this->assertFalse($sailing['manifest_locked']);
        $input = [
            'direction' => $sailing['direction'],
            'departs_at' => $sailing['departs_at'],
            'departure_pier_id' => $sailing['departure_pier_id'],
            'capacity' => $sailing['capacity'],
            'staff_hold' => $sailing['staff_hold'],
        ];
        $saved = $handler->saveSailing($this->eventId, [...$input, 'change_cutoff_hours' => 0, 'manifest_locked' => true], $this->sailingId);
        $this->assertSame(0, $saved['change_cutoff_hours']);
        $this->assertTrue($saved['manifest_locked']);
        $saved = $handler->saveSailing($this->eventId, $input, $this->sailingId);
        $this->assertSame(0, $saved['change_cutoff_hours']);
        $this->assertTrue($saved['manifest_locked']);
        $saved = $handler->saveSailing($this->eventId, [...$input, 'change_cutoff_hours' => null, 'manifest_locked' => false], $this->sailingId);
        $this->assertNull($saved['change_cutoff_hours']);
        $this->assertFalse($saved['manifest_locked']);
    }

    public function test_ferry_checkout_refunds_and_order_cancellation_can_be_resolved_together(): void
    {
        $this->assertInstanceOf(FerryCheckoutService::class, app(FerryCheckoutService::class));
        $this->assertInstanceOf(GroupRefundOrderHandler::class, app(GroupRefundOrderHandler::class));
        $this->assertInstanceOf(OrderCancelService::class, app(OrderCancelService::class));
    }

    public function test_paid_bookings_are_snapshotted_and_resubmission_replaces_the_reservation(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5.25, 'capacity' => 1]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5.25]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $bookings = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->get();
        $this->assertCount(1, $bookings);
        $this->assertEquals(5.25, $bookings->first()->price);
        $this->assertSame(5.25, app(FerryCheckoutService::class)->totalForOrder($this->orderId));
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 12]);
        $details = app(FerryTicketDetailsService::class)->forAttendee($this->eventId, $this->attendeeId);
        $this->assertSame($this->sailingId, $details[0]['sailing_id']);
        $this->assertSame(5.25, $details[0]['price']);
    }

    public function test_requirements_include_the_current_orders_seats_when_reviewing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $service = app(FerryCheckoutService::class);
        $this->assertSame(0, $service->requirements($this->eventId)['sailings']['OUTBOUND'][0]['remaining_seats']);
        $this->assertSame(1, $service->requirements($this->eventId, $this->orderId)['sailings']['OUTBOUND'][0]['remaining_seats']);
    }

    public function test_ticket_details_include_pier_remarks_and_show_prices_only_when_sailings_differ(): void
    {
        $pierId = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('departure_pier_id');
        DB::table('event_ferry_piers')->where('id', $pierId)->update(['short_description' => 'Pier 3 https://example.com']);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $service = app(FerryTicketDetailsService::class);

        $details = $service->forAttendee($this->eventId, $this->attendeeId);
        $this->assertSame('Pier 3 https://example.com', $details[0]['departure_pier']['short_description']);
        $this->assertFalse($details[0]['show_price']);

        $otherSailing = $this->createSailing(capacity: 3);
        DB::table('event_ferry_sailings')->where('id', $otherSailing)->update(['price' => 10]);
        $this->assertTrue($service->forAttendee($this->eventId, $this->attendeeId)[0]['show_price']);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 10]);
        $this->assertFalse($service->forAttendee($this->eventId, $this->attendeeId)[0]['show_price']);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 0]);
        DB::table('event_ferry_sailings')->where('id', $otherSailing)->update(['is_hidden' => true]);
        $this->assertFalse($service->forAttendee($this->eventId, $this->attendeeId)[0]['show_price']);
        DB::table('event_ferry_sailings')->where('id', $otherSailing)->update(['is_hidden' => false]);
        $otherPier = DB::table('event_ferry_sailings')->where('id', $otherSailing)->value('departure_pier_id');
        DB::table('event_ferry_piers')->where('id', $otherPier)->update(['deleted_at' => now()]);
        $this->assertFalse($service->forAttendee($this->eventId, $this->attendeeId)[0]['show_price']);
    }

    public function test_requirements_include_effective_refund_window_for_each_sailing(): void
    {
        DB::table('events')->where('id', $this->eventId)->update(['ferry_refund_window_hours' => 36]);
        $overrideId = $this->createSailing(capacity: 3);
        DB::table('event_ferry_sailings')->where('id', $overrideId)->update(['refund_window_hours' => 12]);

        $sailings = collect(app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND'])->keyBy('id');
        $this->assertSame(36, $sailings[$this->sailingId]['refund_window_hours']);
        $this->assertSame(12, $sailings[$overrideId]['refund_window_hours']);
    }

    public function test_provisional_checkout_requires_and_reserves_a_confirmed_backup_seat(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
            $this->fail('Expected missing backup validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }

        $this->saveRequirements(
            ['OUTBOUND' => $this->sailingId],
            backups: ['OUTBOUND' => $backupId],
        );
        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->first();
        $this->assertSame($backupId, (int) $booking->ferry_sailing_id);
        $this->assertSame($backupId, (int) $booking->backup_sailing_id);
        $this->assertSame($this->sailingId, (int) $booking->provisional_sailing_id);
        $bookingRow = app(FerryBookingRepository::class)->bookings($this->eventId, $backupId, null, true)->first();
        $this->assertSame($this->sailingId, $bookingRow['pending_sailing']['id']);
        $this->assertTrue($bookingRow['can_edit_backup_choice']);
    }

    public function test_organizer_can_edit_a_pending_sailing_backup_choice_before_its_deadline(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 2);
        $newBackupId = $this->createSailing(capacity: 2);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
        $bookingId = (int) DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->value('id');
        $handler = app(FerryBookingHandler::class);

        $handler->updateBackupChoice($this->eventId, $bookingId, ['backup_sailing_id' => $newBackupId]);
        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'id' => $bookingId,
            'ferry_sailing_id' => $newBackupId,
            'backup_sailing_id' => $newBackupId,
            'provisional_sailing_id' => $this->sailingId,
            'refund_if_not_running' => false,
        ]);
        $this->assertSame(2, app(FerryWaitlistService::class)->availableSeats($this->eventId, $backupId));

        $handler->updateBackupChoice($this->eventId, $bookingId, ['backup_sailing_id' => null]);
        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'id' => $bookingId,
            'ferry_sailing_id' => $this->sailingId,
            'backup_sailing_id' => null,
            'provisional_sailing_id' => $this->sailingId,
            'refund_if_not_running' => true,
        ]);

        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['confirmation_status' => 'CONFIRMED']);
        $this->expectException(ValidationException::class);
        $handler->updateBackupChoice($this->eventId, $bookingId, ['backup_sailing_id' => $backupId]);
    }

    public function test_refund_fallback_is_saved_without_reserving_a_backup_and_survives_cancellation(): void
    {
        Mail::fake();
        Queue::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
            'refund_window_hours' => 24,
            'include_processing_fee_on_refund' => false,
        ]);
        DB::table('event_occurrences')->where('id', $this->occurrenceId)->update(['start_date' => now()->addDays(10)]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->first();
        $this->assertSame($this->sailingId, (int) $booking->ferry_sailing_id);
        $this->assertNull($booking->backup_sailing_id);
        $this->assertTrue((bool) $booking->refund_if_not_running);
        $this->assertSame(3, app(FerryWaitlistService::class)->availableSeats($this->eventId, $backupId));
        $this->assertSame(1, DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->count());

        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
            'total_gross' => 10,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update(['total_gross' => 10]);
        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
        $booking = DB::table('attendee_ferry_bookings')->where('id', $booking->id)->first();
        $this->assertNull($booking->provisional_sailing_id);
        $this->assertTrue((bool) $booking->refund_if_not_running);
        $this->assertSame('RELEASED', $booking->status);
        $bookingRow = app(FerryBookingRepository::class)->bookings($this->eventId, $this->sailingId, null, true)->first();
        $this->assertSame('CANCELLED_NOT_MET', $bookingRow['provisional_status']);
        $this->assertSame($this->sailingId, $bookingRow['pending_sailing']['id']);
        $token = DB::table('ferry_provisional_action_tokens')->where('booking_id', $booking->id)->where('action', 'REQUEST_REFUND')->first();
        $this->assertNotNull($token);
        Queue::assertPushed(RefundCancelledProvisionalFerryJob::class, fn ($job) => $job->tokenId === (int) $token->id);
        $this->assertSame(now()->addHours(24)->toDateTimeString(), Carbon::parse($token->refund_deadline_at)->toDateTimeString());
        $staffBooking = app(FerryBookingRepository::class)->bookings($this->eventId, $this->sailingId, null, true)->first();
        $this->assertTrue($staffBooking['refund_if_not_running']);
        $this->assertSame('RELEASED', $staffBooking['booking_status']);

        $refunds = Mockery::mock(GroupRefundOrderHandler::class);
        $refunds->shouldReceive('handle')->once()->withArgs(fn ($eventId, $orderId, $input) => $eventId === $this->eventId && $orderId === $this->orderId
            && $input['notify_buyer'] === false && $input['amount'] === '10.00')->andReturn($this->order());
        $this->app->instance(GroupRefundOrderHandler::class, $refunds);
        app(ProvisionalFerrySailingService::class)->processAutomaticRefund((int) $token->id);
        $this->assertNotNull(DB::table('ferry_provisional_action_tokens')->where('id', $token->id)->value('used_at'));
        Mail::assertQueued(ProvisionalFerrySailingMail::class, fn ($mail) => $mail->content()->with['type'] === 'REFUND_SUBMITTED');
    }

    public function test_group_refund_fallbacks_are_submitted_once_for_an_offline_order(): void
    {
        Mail::fake();
        Queue::fake();
        Event::fake();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->app->instance(EventStatisticsRefundService::class, Mockery::mock(EventStatisticsRefundService::class)->shouldIgnoreMissing());
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        $waitlist = Mockery::mock(FerryWaitlistService::class);
        $waitlist->shouldReceive('processAvailableSeats')->zeroOrMoreTimes();
        $this->app->instance(FerryWaitlistService::class, $waitlist);

        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $secondAttendeeId = (int) DB::table('attendees')->where('order_id', $this->orderId)
            ->where('id', '!=', $this->attendeeId)->value('id');
        $attendeeIds = [$this->attendeeId, $secondAttendeeId];
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 3,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
            'include_processing_fee_on_refund' => false,
        ]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
            'payment_provider' => 'OFFLINE',
            'first_name' => 'Robin',
            'last_name' => 'Buyer',
            'email' => 'buyer@example.test',
            'total_gross' => 20,
            'total_before_additions' => 20,
            'total_refunded' => 0,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update([
            'quantity' => 2,
            'price' => 10,
            'total_gross' => 20,
            'total_before_additions' => 20,
        ]);
        foreach ($attendeeIds as $attendeeId) {
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId,
                'order_id' => $this->orderId,
                'attendee_id' => $attendeeId,
                'direction' => 'OUTBOUND',
                'ferry_sailing_id' => $this->sailingId,
                'provisional_sailing_id' => $this->sailingId,
                'refund_if_not_running' => true,
                'price' => 0,
                'status' => 'CONFIRMED',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
        $tokens = DB::table('ferry_provisional_action_tokens')->where('action', 'REQUEST_REFUND')->orderBy('id')->get();
        $this->assertCount(2, $tokens);
        Queue::assertPushed(RefundCancelledProvisionalFerryJob::class, 1);
        app(ProvisionalFerrySailingService::class)->processAutomaticRefund((int) $tokens[0]->id);

        $this->assertSame(
            ['CANCELLED', 'CANCELLED'],
            DB::table('attendees')->whereIn('id', $attendeeIds)->orderBy('id')->pluck('status')->all(),
        );
        $this->assertSame(1, DB::table('order_refunds')->where('order_id', $this->orderId)->count());
        $this->assertEquals(20, (float) DB::table('order_refunds')->where('order_id', $this->orderId)->value('amount'));
        $this->assertSame('pending_manual', DB::table('order_refunds')->where('order_id', $this->orderId)->value('status'));
        $this->assertSame('REFUND_PENDING', DB::table('orders')->where('id', $this->orderId)->value('refund_status'));
        Mail::assertQueued(ProvisionalManualRefundAlertMail::class, 1);
        Mail::assertQueued(ProvisionalManualRefundAlertMail::class, function (ProvisionalManualRefundAlertMail $mail) {
            $content = $mail->content()->with;

            return $content['buyerName'] === 'Robin Buyer'
                && $content['buyerEmail'] === 'buyer@example.test'
                && $content['orderNumber'] === DB::table('orders')->where('id', $this->orderId)->value('public_id')
                && str_contains($content['orderUrl'], "/manage/event/{$this->eventId}/orders#order-{$this->orderId}");
        });

        app(MarkOfflineOrderRefundedService::class)->mark($this->eventId, $this->orderId, 'Bank reference 123');

        $this->assertSame('REFUNDED', DB::table('orders')->where('id', $this->orderId)->value('refund_status'));
        $this->assertEquals(20, (float) DB::table('orders')->where('id', $this->orderId)->value('total_refunded'));
        $this->assertDatabaseHas('order_refunds', [
            'order_id' => $this->orderId,
            'status' => 'succeeded',
            'reason' => 'Bank reference 123',
        ]);
        $this->assertNotNull(DB::table('order_refunds')->where('order_id', $this->orderId)->value('updated_at'));
    }

    public function test_refund_fallback_rejects_a_backup_or_a_confirmed_sailing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);
        foreach ([
            [['OUTBOUND' => $this->sailingId], ['OUTBOUND' => $backupId]],
            [['OUTBOUND' => $backupId], []],
        ] as [$selection, $backups]) {
            try {
                $this->saveRequirements($selection, backups: $backups, refunds: ['OUTBOUND' => true]);
                $this->fail('Expected conflicting fallback validation');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('products', $exception->errors());
            }
        }
    }

    public function test_cancelled_unpaid_refund_fallback_cannot_continue_to_payment(): void
    {
        Mail::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
        $this->assertDatabaseMissing('ferry_provisional_action_tokens', ['action' => 'REQUEST_REFUND']);
        $this->expectException(ValidationException::class);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_confirmed_refund_fallback_has_no_keep_backup_action(): void
    {
        Mail::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 1,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        app(ProvisionalFerrySailingService::class)->processPaidOrder($this->orderId);
        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'attendee_id' => $this->attendeeId,
            'status' => 'CONFIRMED',
            'refund_if_not_running' => true,
        ]);
        $this->assertDatabaseMissing('ferry_provisional_action_tokens', ['action' => 'KEEP_BACKUP']);
    }

    public function test_zero_cost_refund_fallback_does_not_queue_a_refund(): void
    {
        Mail::fake();
        Queue::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'NO_PAYMENT_REQUIRED',
        ]);
        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
        Queue::assertNotPushed(RefundCancelledProvisionalFerryJob::class);
        $this->assertDatabaseMissing('ferry_provisional_action_tokens', ['action' => 'REQUEST_REFUND']);
        Mail::assertQueued(ProvisionalFerrySailingMail::class, fn ($mail) => $mail->content()->with['type'] === 'CANCELLED');
    }

    public function test_failed_automatic_refund_sends_one_failure_notice_without_refund_links(): void
    {
        Mail::fake();
        Queue::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
            'include_processing_fee_on_refund' => false,
        ]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
            'total_gross' => 10,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update(['total_gross' => 10]);
        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
        $token = DB::table('ferry_provisional_action_tokens')->where('action', 'REQUEST_REFUND')->first();
        $refunds = Mockery::mock(GroupRefundOrderHandler::class);
        $refunds->shouldReceive('handle')->once()->andThrow(new RefundNotPossibleException('Refund failed'));
        $this->app->instance(GroupRefundOrderHandler::class, $refunds);
        $job = new RefundCancelledProvisionalFerryJob((int) $token->id);
        try {
            $job->handle(app(ProvisionalFerrySailingService::class));
            $this->fail('Expected refund failure');
        } catch (RefundNotPossibleException $exception) {
            $this->assertSame('Refund failed', $exception->getMessage());
        }
        $this->assertNull(DB::table('ferry_provisional_action_tokens')->where('id', $token->id)->value('used_at'));
        $job->failed(null);
        $job->failed(null);
        Mail::assertQueued(ProvisionalFerrySailingMail::class, 1);
        Mail::assertQueued(ProvisionalFerrySailingMail::class, function ($mail) {
            $this->assertSame('REFUND_FAILED', $mail->content()->with['type']);
            $body = $mail->render();
            $this->assertStringContainsString('Your refund could not be submitted.', $body);
            $this->assertStringNotContainsString('Request a refund', $body);
            $this->assertStringNotContainsString('Change to another sailing', $body);

            return true;
        });
    }

    public function test_automatic_refund_does_not_submit_after_its_deadline(): void
    {
        Mail::fake();
        Queue::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
            'total_gross' => 10,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update(['total_gross' => 10]);
        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
        $token = DB::table('ferry_provisional_action_tokens')->where('action', 'REQUEST_REFUND')->first();
        DB::table('ferry_provisional_action_tokens')->where('id', $token->id)->update(['refund_deadline_at' => now()->subSecond()]);
        $refunds = Mockery::mock(GroupRefundOrderHandler::class);
        $refunds->shouldNotReceive('handle');
        $this->app->instance(GroupRefundOrderHandler::class, $refunds);
        $this->expectException(HttpException::class);
        app(ProvisionalFerrySailingService::class)->processAutomaticRefund((int) $token->id);
    }

    public function test_paid_checkout_immediately_confirms_a_provisional_sailing_that_reaches_its_minimum(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 1,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        $backupId = $this->createSailing(capacity: 3);

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);

        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->first();
        $this->assertSame('CONFIRMED', DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('confirmation_status'));
        $this->assertSame($this->sailingId, (int) $booking->ferry_sailing_id);
        $this->assertNull($booking->provisional_sailing_id);
        $sailings = app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND'];
        $this->assertSame(1, collect($sailings)->firstWhere('id', $this->sailingId)['min_passengers']);
    }

    public function test_sailing_with_provisional_opt_ins_cannot_be_deleted(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);

        try {
            app(FerryService::class)->deleteSailing($this->eventId, $this->sailingId);
            $this->fail('Expected provisional booking deletion guard');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sailing_id', $exception->errors());
        }

        $this->assertNull(DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('deleted_at'));
    }

    public function test_sailing_with_existing_bookings_cannot_become_provisional(): void
    {
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $sailing = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->first();

        try {
            app(FerryService::class)->saveSailing($this->eventId, [
                'direction' => $sailing->direction,
                'departs_at' => $sailing->departs_at,
                'arrives_at' => $sailing->arrives_at,
                'departure_pier_id' => $sailing->departure_pier_id,
                'arrival_label' => $sailing->arrival_label,
                'capacity' => $sailing->capacity,
                'staff_hold' => $sailing->staff_hold,
                'min_passengers' => 1,
                'confirmation_deadline_at' => now()->addHour(),
            ], $this->sailingId);
            $this->fail('Expected existing booking validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('min_passengers', $exception->errors());
        }
    }

    public function test_switching_away_from_a_provisional_sailing_clears_the_opt_in_and_keeps_the_backup_booking(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
        $this->saveRequirements(['OUTBOUND' => $backupId]);

        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->first();
        $this->assertSame($backupId, (int) $booking->ferry_sailing_id);
        $this->assertNull($booking->provisional_sailing_id);
        $this->assertNull($booking->backup_sailing_id);
    }

    public function test_unpaid_provisional_opt_ins_do_not_confirm_but_paid_opt_ins_move_from_backup(): void
    {
        Mail::fake();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 1,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);

        $service = app(ProvisionalFerrySailingService::class);
        $this->assertSame(0, $service->paidOptInCount($this->sailingId));
        $this->assertFalse($service->confirmIfReady($this->eventId, $this->sailingId));

        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        DB::table('attendees')->where('id', $this->attendeeId)->update(['status' => 'ACTIVE']);
        $service->processPaidOrder($this->orderId);

        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->first();
        $this->assertSame($this->sailingId, (int) $booking->ferry_sailing_id);
        $this->assertNull($booking->provisional_sailing_id);
        $this->assertSame($backupId, (int) $booking->backup_sailing_id);
        $this->assertSame('CONFIRMED', DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('confirmation_status'));
        $this->assertDatabaseHas('ferry_provisional_action_tokens', [
            'booking_id' => $booking->id,
            'action' => 'KEEP_BACKUP',
        ]);
    }

    public function test_manual_confirmation_moves_paid_opt_ins_below_the_minimum(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        DB::table('attendees')->where('id', $this->attendeeId)->update(['status' => 'ACTIVE']);
        $service = app(ProvisionalFerrySailingService::class);
        $service->processPaidOrder($this->orderId);

        $this->assertSame('PROVISIONAL', DB::table('event_ferry_sailings')
            ->where('id', $this->sailingId)->value('confirmation_status'));
        $this->assertTrue($service->confirmIfReady($this->eventId, $this->sailingId, override: true));
        $this->assertSame($this->sailingId, (int) DB::table('attendee_ferry_bookings')
            ->where('attendee_id', $this->attendeeId)->value('ferry_sailing_id'));
    }

    public function test_keep_backup_action_moves_the_booking_back_to_its_confirmed_backup(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 1,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        DB::table('attendees')->where('id', $this->attendeeId)->update(['status' => 'ACTIVE']);
        app(ProvisionalFerrySailingService::class)->processPaidOrder($this->orderId);
        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->first();
        $token = 'keep-backup-token';
        DB::table('ferry_provisional_action_tokens')->insert([
            'event_id' => $this->eventId,
            'booking_id' => $booking->id,
            'attendee_id' => $this->attendeeId,
            'provisional_sailing_id' => $this->sailingId,
            'action' => 'KEEP_BACKUP',
            'token_hash' => hash('sha256', $token),
            'request_id' => (string) Str::uuid(),
            'include_processing_fee' => true,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ProvisionalFerrySailingService::class)->performAction($token);

        $updated = DB::table('attendee_ferry_bookings')->where('id', $booking->id)->first();
        $this->assertSame($backupId, (int) $updated->ferry_sailing_id);
        $this->assertNull($updated->backup_sailing_id);
        $this->assertNotNull(DB::table('ferry_provisional_action_tokens')->where('token_hash', hash('sha256', $token))->value('used_at'));
    }

    public function test_partial_refund_does_not_exclude_other_active_attendees_from_the_opt_in_count(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::COMPLETED->name,
            'payment_status' => 'PAYMENT_RECEIVED',
            'refund_status' => 'PARTIALLY_REFUNDED',
        ]);
        DB::table('attendees')->where('id', $this->attendeeId)->update(['status' => 'ACTIVE']);
        app(ProvisionalFerrySailingService::class)->processPaidOrder($this->orderId);

        $this->assertSame(1, app(ProvisionalFerrySailingService::class)->paidOptInCount($this->sailingId));
    }

    public function test_payment_after_the_decision_deadline_does_not_count_toward_confirmation(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-01-01 10:00:00', 'UTC'));
        try {
            DB::table('orders')->where('id', $this->orderId)->update(['reserved_until' => now()->addHours(3)]);
            DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
                'min_passengers' => 1,
                'confirmation_deadline_at' => now()->addHour(),
                'confirmation_status' => 'PROVISIONAL',
                'departs_at' => now()->addDays(3),
            ]);
            $backupId = $this->createSailing(capacity: 3);
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
            Carbon::setTestNow(now()->addHours(2));
            DB::table('orders')->where('id', $this->orderId)->update([
                'status' => OrderStatus::COMPLETED->name,
                'payment_status' => 'PAYMENT_RECEIVED',
            ]);
            DB::table('attendees')->where('id', $this->attendeeId)->update(['status' => 'ACTIVE']);

            $service = app(ProvisionalFerrySailingService::class);
            $service->processPaidOrder($this->orderId);

            $this->assertSame(0, $service->paidOptInCount($this->sailingId));
            $this->assertSame('PROVISIONAL', DB::table('event_ferry_sailings')
                ->where('id', $this->sailingId)->value('confirmation_status'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cancellation_saves_the_resolved_refund_deadline_on_the_notice_token(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-01-01 12:00:00', 'UTC'));
        Mail::fake();
        try {
            DB::table('event_occurrences')->where('id', $this->occurrenceId)->update([
                'start_date' => now()->addDays(10),
            ]);
            DB::table('events')->where('id', $this->eventId)->update(['ferry_refund_window_hours' => 72]);
            DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
                'confirmation_status' => 'PROVISIONAL',
                'min_passengers' => 2,
                'confirmation_deadline_at' => now()->addDay(),
                'refund_window_hours' => 48,
                'departs_at' => now()->addDays(10),
            ]);
            $backupId = $this->createSailing(capacity: 3);
            DB::table('event_ferry_sailings')->where('id', $backupId)->update(['departs_at' => now()->addDays(10)]);
            DB::table('orders')->where('id', $this->orderId)->update([
                'status' => OrderStatus::COMPLETED->name,
                'payment_status' => 'PAYMENT_RECEIVED',
                'email' => 'buyer@example.test',
            ]);
            DB::table('attendees')->where('id', $this->attendeeId)->update(['status' => 'ACTIVE']);
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId,
                'order_id' => $this->orderId,
                'attendee_id' => $this->attendeeId,
                'direction' => 'OUTBOUND',
                'ferry_sailing_id' => $backupId,
                'provisional_sailing_id' => $this->sailingId,
                'backup_sailing_id' => $backupId,
                'price' => 0,
                'status' => 'CONFIRMED',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $this->sailingId);
            $token = DB::table('ferry_provisional_action_tokens')->where('action', 'REQUEST_REFUND')->first();
            $this->assertSame(now()->addHours(48)->toDateTimeString(), Carbon::parse($token->refund_deadline_at)->toDateTimeString());

            DB::table('events')->where('id', $this->eventId)->update(['ferry_refund_window_hours' => 1]);
            DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['refund_window_hours' => 1]);
            $this->assertSame(now()->addHours(48)->toDateTimeString(), Carbon::parse(
                DB::table('ferry_provisional_action_tokens')->where('id', $token->id)->value('refund_deadline_at'),
            )->toDateTimeString());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_overdue_sailing_evaluation_cancels_once_and_does_not_duplicate_action_tokens(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'confirmation_status' => 'PROVISIONAL',
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->subMinute(),
        ]);
        $backupId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], backups: ['OUTBOUND' => $backupId]);
        $service = app(ProvisionalFerrySailingService::class);

        $service->evaluateDeadlines();
        $tokenCount = DB::table('ferry_provisional_action_tokens')->count();
        $service->evaluateDeadlines();

        $this->assertSame('CANCELLED_NOT_MET', DB::table('event_ferry_sailings')
            ->where('id', $this->sailingId)->value('confirmation_status'));
        $this->assertSame($tokenCount, DB::table('ferry_provisional_action_tokens')->count());
    }

    public function test_departed_sailings_are_hidden_and_rejected_but_one_minute_ahead_is_available(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'UTC'));
        try {
            DB::table('events')->where('id', $this->eventId)->update(['timezone' => 'Asia/Hong_Kong']);
            DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['departs_at' => '2026-06-01 18:00:00']);
            $futureId = $this->createSailing(capacity: 3);
            DB::table('event_ferry_sailings')->where('id', $futureId)->update(['departs_at' => '2026-06-01 18:01:00']);

            $sailings = app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND'];
            $this->assertSame([$futureId], array_column($sailings, 'id'));
            try {
                $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
                $this->fail('Expected departed sailing validation');
            } catch (ValidationException $exception) {
                $this->assertSame('This ferry sailing has already departed. Please choose a later sailing.', $exception->errors()['products'][0]);
            }
            $this->saveRequirements(['OUTBOUND' => $futureId]);
            $this->assertSame($futureId, (int) DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('ferry_sailing_id'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_existing_booking_remains_valid_after_departure(): void
    {
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $offlineOrderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $completedOrderId = $this->createActiveBooking(OrderStatus::COMPLETED->name);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['departs_at' => now()->subMinute()]);

        $this->assertSame([], app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND']);
        foreach ([$this->orderId, $offlineOrderId, $completedOrderId] as $orderId) {
            $order = app(OrderRepositoryInterface::class)->findById($orderId);
            app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($order);
        }
        $this->assertSame($this->sailingId, app(FerryTicketDetailsService::class)->forAttendee($this->eventId, $this->attendeeId)[0]['sailing_id']);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $this->assertSame($this->sailingId, (int) DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('ferry_sailing_id'));
    }

    public function test_queued_offer_and_reminder_are_not_sent_after_departure(): void
    {
        $event = app(EventRepositoryInterface::class)->findById($this->eventId);
        $sailing = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->first();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['departs_at' => now()->subMinute()]);

        foreach (['OFFER', 'REMINDER'] as $type) {
            $mail = new FerryWaitlistMail(
                type: $type,
                event: $event,
                eventSettings: null,
                sailing: $sailing,
                deadline: null,
                timezone: 'UTC',
                actionUrl: null,
                releaseUrl: null,
                manageUrl: null,
                rejoinUrl: null,
                position: null,
                heldSeats: null,
            );
            $this->assertNull($mail->send(null));
        }
    }

    public function test_checkout_resubmission_preserves_omitted_departed_booking_and_fare(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['email' => 'buyer@example.test', 'total_gross' => 5]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['departs_at' => now()->subMinute()]);

        $order = app(OrderRepositoryInterface::class)->loadRelation(OrderItemDomainObject::class)->findById($this->orderId);
        $this->assertSame(5.0, app(FerryCheckoutService::class)->quote($order, collect([
            new CompleteOrderProductDataDTO(product_price_id: $this->priceId),
        ])));
        $this->saveRequirements([]);
        $booking = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        $this->assertSame($this->sailingId, (int) $booking->ferry_sailing_id);
        $this->assertEquals(5, $booking->price);
    }

    public function test_departed_sailing_rejects_waitlist_joins_and_rejoins(): void
    {
        $attendeeShortId = DB::table('attendees')->where('id', $this->attendeeId)->value('short_id');
        $entryId = $this->insertWaitlistEntry($this->orderId, [$this->attendeeId], 'PAUSED', 1);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['departs_at' => now()->subMinute()]);
        $waitlist = app(FerryWaitlistService::class);

        foreach ([
            fn () => $waitlist->join($this->eventId, $this->sailingId, [$attendeeShortId], 'ANY_SINGLE_SEAT'),
            fn () => $waitlist->joinFromCheckout($this->eventId, $this->sailingId, $this->orderId, [$this->attendeeId], 'ANY_SINGLE_SEAT'),
            fn () => $waitlist->rejoin('manage-'.$this->orderId, $this->eventId),
            fn () => $waitlist->updateAdminEntry($this->eventId, $entryId, 'WAITING'),
        ] as $join) {
            try {
                $join();
                $this->fail('Expected departed sailing validation');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('sailing_id', $exception->errors());
            }
        }
        $this->assertSame('PAUSED', DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('status'));
    }

    public function test_departed_sailing_neither_offers_nor_counts_late_claim_as_missed(): void
    {
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $attendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->value('id');
        $offeredId = $this->insertWaitlistEntry($orderId, [$attendeeId], 'OFFERED', 1);
        $waitingOrderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $waitingAttendeeId = (int) DB::table('attendees')->where('order_id', $waitingOrderId)->value('id');
        $waitingId = $this->insertWaitlistEntry($waitingOrderId, [$waitingAttendeeId], 'WAITING', 2);
        $offerId = $this->insertWaitlistOffer($offeredId, 'departed-offer', 1, now()->subMinute());
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['departs_at' => now()->subMinute()]);

        $waitlist = app(FerryWaitlistService::class);
        $result = $waitlist->processOfferAction('departed-offer', $this->eventId, 'claim');
        $this->assertSame('UNAVAILABLE', $result['status']);
        $this->assertSame('This ferry sailing has already departed. Please choose a later sailing.', $result['message']);
        $waitlist->processAvailableSeats($this->eventId, $this->sailingId);
        $waitlist->processExpiredOffers();

        $this->assertSame(0, (int) DB::table('ferry_waitlist_entries')->where('id', $offeredId)->value('missed_offers_count'));
        $this->assertSame('EXPIRED', DB::table('ferry_waitlist_offers')->where('id', $offerId)->value('status'));
        $this->assertSame(0, DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $waitingId)->count());
        $this->assertSame('WAITING', DB::table('ferry_waitlist_entries')->where('id', $waitingId)->value('status'));
    }

    public function test_resubmission_preserves_released_bookings_when_changing_and_rebooking_a_sailing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $otherSailing = $this->createSailing(capacity: 1);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $original = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $this->assertSame($original->id, DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('id'));

        $this->saveRequirements(['OUTBOUND' => $otherSailing]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $bookings = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->orderBy('id')->get();
        $this->assertCount(3, $bookings);
        $this->assertSame(['RELEASED', 'RELEASED', 'RESERVED'], $bookings->pluck('status')->all());
        $this->assertEquals([$this->sailingId, $otherSailing, $this->sailingId], $bookings->pluck('ferry_sailing_id')->all());
        $this->assertSame($original->id, $bookings[0]->id);
        $this->assertSame(0, app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND'][0]['remaining_seats']);
    }

    public function test_resubmission_refreshes_an_unfixed_price_without_replacing_the_booking(): void
    {
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $bookingId = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('id');
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);

        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $booking = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->sole();
        $this->assertSame($bookingId, $booking->id);
        $this->assertEquals(5, $booking->price);
    }

    public function test_departed_booking_is_retained_without_losing_released_history(): void
    {
        $otherSailing = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $this->saveRequirements(['OUTBOUND' => $otherSailing]);
        $activeId = DB::table('attendee_ferry_bookings')
            ->where('order_id', $this->orderId)->where('status', 'RESERVED')->value('id');
        DB::table('event_ferry_sailings')->whereIn('id', [$this->sailingId, $otherSailing])
            ->update(['departs_at' => now()->subMinute()]);

        $this->saveRequirements([]);
        $bookings = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->orderBy('id')->get();
        $this->assertSame(['RELEASED', 'RESERVED'], $bookings->pluck('status')->all());
        $this->assertSame($activeId, $bookings[1]->id);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
            $this->fail('Expected departed sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame('This ferry sailing has already departed. Please choose a later sailing.', $exception->errors()['products'][0]);
        }
        $this->assertSame(['RELEASED', 'RESERVED'], DB::table('attendee_ferry_bookings')
            ->where('order_id', $this->orderId)->orderBy('id')->pluck('status')->all());
    }

    public function test_only_one_active_booking_per_attendee_and_direction_is_allowed(): void
    {
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $booking = (array) DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        unset($booking['id']);
        $booking['status'] = 'CONFIRMED';

        try {
            DB::transaction(fn () => DB::table('attendee_ferry_bookings')->insert($booking));
            $this->fail('Expected the active booking uniqueness constraint');
        } catch (QueryException $exception) {
            $this->assertSame('23505', $exception->errorInfo[0]);
        }
    }

    public function test_full_sailing_is_rejected_and_offline_orders_hold_seats(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);

        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertSame(0, $requirements['sailings']['OUTBOUND'][0]['remaining_seats']);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
            $this->fail('Expected full sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame('The selected ferry sailing is full.', $exception->errors()['products'][0]);
        }
    }

    public function test_active_waitlist_offers_are_excluded_from_public_capacity(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 2]);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $attendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->value('id');
        $entryId = $this->insertWaitlistEntry($orderId, [$attendeeId], 'OFFERED', 1);
        $this->insertWaitlistOffer($entryId, 'offered-token', 1, now()->addHours(12));

        $snapshot = app(FerryWaitlistService::class)->capacitySnapshot($this->eventId, $this->sailingId);

        $this->assertSame(2, $snapshot['bookable_capacity']);
        $this->assertSame(1, $snapshot['active_booked_seats']);
        $this->assertSame(1, $snapshot['active_waitlist_holds']);
        $this->assertSame(0, $snapshot['public_available']);
        $this->assertSame(
            0,
            app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND'][0]['remaining_seats'],
        );
    }

    public function test_expired_offer_stays_private_until_cascade_processing_releases_it(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 2]);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $attendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->value('id');
        $entryId = $this->insertWaitlistEntry($orderId, [$attendeeId], 'OFFERED', 1);
        $this->insertWaitlistOffer($entryId, 'pending-cascade-token', 1, now()->subMinute());

        $waitlist = app(FerryWaitlistService::class);
        $this->assertSame(0, $waitlist->capacitySnapshot($this->eventId, $this->sailingId)['public_available']);

        $waitlist->processExpiredOffers();

        $this->assertSame(1, $waitlist->capacitySnapshot($this->eventId, $this->sailingId)['public_available']);
    }

    public function test_expired_offer_cascades_and_late_guest_keeps_their_queue_position(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $sourceSailingId = $this->createSailing(capacity: 3);
        $firstOrderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $secondOrderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')
            ->whereIn('order_id', [$firstOrderId, $secondOrderId])
            ->update(['ferry_sailing_id' => $sourceSailingId]);
        $firstAttendeeId = (int) DB::table('attendees')->where('order_id', $firstOrderId)->value('id');
        $secondAttendeeId = (int) DB::table('attendees')->where('order_id', $secondOrderId)->value('id');
        $firstEntryId = $this->insertWaitlistEntry($firstOrderId, [$firstAttendeeId], 'OFFERED', 1);
        $secondEntryId = $this->insertWaitlistEntry($secondOrderId, [$secondAttendeeId], 'WAITING', 2);
        $firstOfferId = $this->insertWaitlistOffer($firstEntryId, 'expired-token', 1, now()->subMinute());

        app(FerryWaitlistService::class)->processExpiredOffers();

        $secondOffer = DB::table('ferry_waitlist_offers')
            ->where('ferry_waitlist_entry_id', $secondEntryId)
            ->where('status', 'OFFERED')
            ->first();
        $this->assertNotNull($secondOffer);
        $this->assertSame(0, app(FerryWaitlistService::class)->availableSeats($this->eventId, $this->sailingId));

        $result = app(FerryWaitlistService::class)->processOfferAction(
            'expired-token',
            $this->eventId,
            'claim',
        );

        $this->assertSame('MISSED', $result['status']);
        $this->assertSame('EXPIRED_KEPT_FIRST', DB::table('ferry_waitlist_entries')->where('id', $firstEntryId)->value('status'));
        $this->assertSame(1, DB::table('ferry_waitlist_entries')->where('id', $firstEntryId)->value('position'));
        $this->assertSame('EXPIRED', DB::table('ferry_waitlist_offers')->where('id', $firstOfferId)->value('status'));
        $this->assertSame('OFFERED', DB::table('ferry_waitlist_entries')->where('id', $secondEntryId)->value('status'));
        $this->assertGreaterThan(now()->addHours(11), Carbon::parse($secondOffer->expires_at));
    }

    public function test_released_offer_cannot_be_claimed_from_its_old_link(): void
    {
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $attendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->value('id');
        $entryId = $this->insertWaitlistEntry($orderId, [$attendeeId], 'OFFERED', 1);
        $this->insertWaitlistOffer($entryId, 'released-token', 1, now()->addHours(12));

        $waitlist = app(FerryWaitlistService::class);
        $this->assertSame('LEFT', $waitlist->processOfferAction('released-token', $this->eventId, 'release')['status']);
        $this->assertSame(
            'UNAVAILABLE',
            $waitlist->processOfferAction('released-token', $this->eventId, 'claim')['status'],
        );
        $this->assertSame('LEFT', DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('status'));
    }

    public function test_checkout_retry_updates_a_waiting_entry_to_the_current_group_selection(): void
    {
        $sourceSailingId = $this->createSailing(capacity: 3);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->update(['ferry_sailing_id' => $sourceSailingId]);
        $attendeeIds = DB::table('attendees')->where('order_id', $orderId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->insertAttendee($orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $staleAttendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->orderByDesc('id')->value('id');
        $entryId = $this->insertWaitlistEntry($orderId, [$staleAttendeeId], 'WAITING', 1);

        app(FerryWaitlistService::class)->joinFromCheckout(
            $this->eventId,
            $this->sailingId,
            $orderId,
            $attendeeIds,
            'WHOLE_GROUP',
        );

        $entry = DB::table('ferry_waitlist_entries')->where('id', $entryId)->first();
        $this->assertSame(json_encode($attendeeIds), $entry->attendee_ids);
        $this->assertSame('WHOLE_GROUP', $entry->preference);
    }

    public function test_claim_moves_the_booking_and_releases_the_previous_sailing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $sourceSailingId = $this->createSailing(capacity: 3);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->update(['ferry_sailing_id' => $sourceSailingId]);
        $attendee = DB::table('attendees')->where('order_id', $orderId)->first();
        $entryId = $this->insertWaitlistEntry($orderId, [(int) $attendee->id], 'OFFERED', 1);
        $this->insertWaitlistOffer($entryId, 'claim-token', 1, now()->addHours(12), [(int) $attendee->id]);

        $result = app(FerryWaitlistService::class)->processOfferAction(
            'claim-token',
            $this->eventId,
            'claim',
            [$attendee->short_id],
        );

        $this->assertSame('CLAIMED', $result['status']);
        $this->assertSame($this->sailingId, (int) DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->value('ferry_sailing_id'));
        $this->assertSame('CLAIMED', DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('status'));
        $this->assertSame('CLAIMED', DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entryId)->value('status'));
        $this->assertSame(3, app(FerryWaitlistService::class)->capacitySnapshot($this->eventId, $sourceSailingId)['public_available']);
    }

    public function test_waitlist_claim_replaces_refund_fallback_without_a_backup(): void
    {
        $sourceId = $this->createSailing(capacity: 3);
        DB::table('event_ferry_sailings')->where('id', $sourceId)->update(['confirmation_status' => 'PROVISIONAL']);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->update([
            'ferry_sailing_id' => $sourceId,
            'provisional_sailing_id' => $sourceId,
            'refund_if_not_running' => true,
        ]);
        $attendee = DB::table('attendees')->where('order_id', $orderId)->first();
        $entryId = $this->insertWaitlistEntry($orderId, [(int) $attendee->id], 'OFFERED', 1);
        $this->insertWaitlistOffer($entryId, 'refund-claim-token', 1, now()->addHours(12), [(int) $attendee->id]);
        $result = app(FerryWaitlistService::class)->processOfferAction('refund-claim-token', $this->eventId, 'claim', [$attendee->short_id]);
        $this->assertSame('CLAIMED', $result['status']);
        $booking = DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->first();
        $this->assertSame($this->sailingId, (int) $booking->ferry_sailing_id);
        $this->assertNull($booking->backup_sailing_id);
        $this->assertNull($booking->provisional_sailing_id);
        $this->assertTrue((bool) $booking->refund_if_not_running);
    }

    public function test_staff_move_clears_the_refund_fallback_opt_in(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $targetId = $this->createSailing(capacity: 3);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId], refunds: ['OUTBOUND' => true]);
        $bookingId = (int) DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendeeId)->value('id');
        app(FerryBookingRepository::class)->move($this->eventId, $bookingId, $targetId, false);
        $booking = DB::table('attendee_ferry_bookings')->where('id', $bookingId)->first();
        $this->assertNull($booking->provisional_sailing_id);
        $this->assertTrue((bool) $booking->refund_if_not_running);
        $this->assertSame($targetId, (int) $booking->ferry_sailing_id);
    }

    public function test_whole_group_waits_until_all_group_seats_are_available(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $sourceSailingId = $this->createSailing(capacity: 3);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->update(['ferry_sailing_id' => $sourceSailingId]);
        $this->insertAttendee($orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $secondAttendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->orderByDesc('id')->value('id');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $orderId,
            'attendee_id' => $secondAttendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $sourceSailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $attendeeIds = DB::table('attendees')->where('order_id', $orderId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $entryId = $this->insertWaitlistEntry($orderId, $attendeeIds, 'WAITING', 1, 'WHOLE_GROUP');

        $waitlist = app(FerryWaitlistService::class);
        $waitlist->processAvailableSeats($this->eventId, $this->sailingId);
        $this->assertSame(0, DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entryId)->count());

        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 2]);
        $waitlist->processAvailableSeats($this->eventId, $this->sailingId);

        $offer = DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entryId)->first();
        $this->assertNotNull($offer);
        $this->assertSame(2, (int) $offer->held_seats);
    }

    public function test_second_missed_offer_pauses_entry_and_rejoin_resets_it_at_back_of_queue(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $sourceSailingId = $this->createSailing(capacity: 3);
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')->where('order_id', $orderId)->update(['ferry_sailing_id' => $sourceSailingId]);
        $attendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->value('id');
        $entryId = $this->insertWaitlistEntry($orderId, [$attendeeId], 'WAITING', 1);
        $waitlist = app(FerryWaitlistService::class);

        $waitlist->processAvailableSeats($this->eventId, $this->sailingId);
        DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entryId)->where('status', 'OFFERED')
            ->update(['expires_at' => now()->subMinute()]);
        $waitlist->processExpiredOffers();
        $this->assertSame('EXPIRED_KEPT_FIRST', DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('status'));

        $waitlist->processAvailableSeats($this->eventId, $this->sailingId);
        DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entryId)->where('status', 'OFFERED')
            ->update(['expires_at' => now()->subMinute()]);
        $waitlist->processExpiredOffers();
        $this->assertSame('PAUSED', DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('status'));

        $secondOrderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('attendee_ferry_bookings')->where('order_id', $secondOrderId)->update(['ferry_sailing_id' => $sourceSailingId]);
        $secondAttendeeId = (int) DB::table('attendees')->where('order_id', $secondOrderId)->value('id');
        $secondEntryId = $this->insertWaitlistEntry($secondOrderId, [$secondAttendeeId], 'WAITING', 2);

        $result = $waitlist->rejoin('manage-'.$orderId, $this->eventId);

        $this->assertSame(2, $result['position']);
        $this->assertSame(0, DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('missed_offers_count'));
        $this->assertSame('WAITING', DB::table('ferry_waitlist_entries')->where('id', $entryId)->value('status'));
        $this->assertSame('OFFERED', DB::table('ferry_waitlist_entries')->where('id', $secondEntryId)->value('status'));
    }

    public function test_offer_reminder_is_recorded_only_once(): void
    {
        $orderId = $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $attendeeId = (int) DB::table('attendees')->where('order_id', $orderId)->value('id');
        $entryId = $this->insertWaitlistEntry($orderId, [$attendeeId], 'OFFERED', 1);
        $offerId = $this->insertWaitlistOffer($entryId, 'reminder-token', 1, now()->addMinutes(110));

        $service = app(FerryWaitlistService::class);
        $service->processExpiredOffers();
        $sentAt = DB::table('ferry_waitlist_offers')->where('id', $offerId)->value('reminder_sent_at');
        $this->assertNotNull($sentAt);

        $service->processExpiredOffers();

        $this->assertSame($sentAt, DB::table('ferry_waitlist_offers')->where('id', $offerId)->value('reminder_sent_at'));
    }

    public function test_expired_cancelled_and_refunded_orders_release_bookings(): void
    {
        $expired = $this->createActiveBooking(OrderStatus::RESERVED->name, now()->subMinute());
        $cancelled = $this->createActiveBooking(OrderStatus::CANCELLED->name);
        $refunded = $this->createActiveBooking(OrderStatus::COMPLETED->name);
        DB::table('orders')->where('id', $refunded)->update(['refund_status' => 'REFUNDED']);

        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 6]);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);

        $this->assertSame(6, $requirements['sailings']['OUTBOUND'][0]['remaining_seats']);
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('order_id', $expired)->value('status'));
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('order_id', $cancelled)->value('status'));
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('order_id', $refunded)->value('status'));
    }

    public function test_payment_guard_rejects_a_sailing_that_becomes_paid_after_booking(): void
    {
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $this->orderId,
            'attendee_id' => $this->attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $this->sailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);

        try {
            app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
            $this->fail('Expected paid sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Ferry prices have changed. Please review your ferry selections.',
                $exception->errors()['ferry_sailings'][0],
            );
        }
    }

    public function test_offline_order_requires_review_when_sailing_price_changes(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        DB::table('orders')->where('id', $this->orderId)->update(['status' => OrderStatus::AWAITING_OFFLINE_PAYMENT->name]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 10]);

        $this->assertSame(5.0, app(FerryCheckoutService::class)->totalForOrder($this->orderId));
        $this->expectException(ValidationException::class);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_manually_moved_booking_keeps_its_snapshot_without_stale_price_failure(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $targetId = $this->createSailing(capacity: 3);
        DB::table('event_ferry_sailings')->where('id', $targetId)->update(['price' => 12]);
        $bookingId = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('id');

        app(FerryBookingRepository::class)->move($this->eventId, $bookingId, $targetId, false);

        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
        $this->assertSame(5.0, app(FerryCheckoutService::class)->totalForOrder($this->orderId));
        DB::table('orders')->where('id', $this->orderId)->update(['email' => 'buyer@example.test']);
        $order = app(OrderRepositoryInterface::class)->loadRelation(OrderItemDomainObject::class)->findById($this->orderId);
        $this->assertSame(5.0, app(FerryCheckoutService::class)->quote($order, collect([
            new CompleteOrderProductDataDTO(product_price_id: $this->priceId, ferry_sailings: ['OUTBOUND' => $targetId]),
        ])));
        $this->saveRequirements(['OUTBOUND' => $targetId]);
        $booking = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        $this->assertEquals(5, $booking->price);
        $this->assertTrue(filter_var($booking->price_fixed, FILTER_VALIDATE_BOOLEAN));
    }

    public function test_group_only_rules_and_confirmation_phrase_are_required_for_group_orders(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupRuleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Group rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'is_group_only' => true,
            'is_active' => true,
            'sort_order' => 1,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $attendees = DB::table('attendees')->where('order_id', $this->orderId)->get(['short_id']);
        $created = $attendees->map(fn ($attendee) => new CreatedProductDataDTO(
            productRequestData: new CompleteOrderProductDataDTO(
                product_price_id: $this->priceId,
                ferry_sailings: ['OUTBOUND' => $this->sailingId],
            ),
            shortId: $attendee->short_id,
        ));

        try {
            DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
                $this->order(),
                $created,
                ['agreed_rule_ids' => [], 'confirmation_phrase' => 'I agree'],
            ));
            $this->fail('Expected missing group-only rule validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }

        $this->assertSame($groupRuleId, DB::table('event_community_rules')->where('id', $groupRuleId)->value('id'));
    }

    public function test_wrong_community_rule_confirmation_phrase_is_rejected(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'is_group_only' => false,
            'is_active' => true,
            'sort_order' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::transaction(fn () => $this->saveRequirements(
                ['OUTBOUND' => $this->sailingId],
                ['agreed_rule_ids' => [$ruleId], 'confirmation_phrase' => 'wrong'],
            ));
            $this->fail('Expected confirmation phrase validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }
    }

    public function test_duplicate_agreed_rule_ids_are_normalized_when_saving_and_enforcing(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'is_group_only' => false,
            'is_active' => true,
            'sort_order' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->saveRequirements(
            ['OUTBOUND' => $this->sailingId],
            ['agreed_rule_ids' => [$ruleId, $ruleId], 'confirmation_phrase' => 'I agree'],
        );

        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->first();
        $this->assertSame([$ruleId], json_decode($agreement->agreed_rule_ids, true));
        $this->assertNull($agreement->rule_confirmation_phrases);

        DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update([
            'agreed_rule_ids' => json_encode([$ruleId, $ruleId]),
        ]);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_per_rule_phrases_are_saved_and_rechecked_before_payment(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'Global',
            'phrase_mode' => 'PER_RULE',
            'rules_version' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = $this->insertCommunityRule('Respect everyone');
        $checkboxId = $this->insertCommunityRule(null);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertSame('PER_RULE', $requirements['community_rules']['settings']['phrase_mode']);
        $this->assertSame('Respect everyone', $requirements['community_rules']['rules'][0]['confirmation_phrase']);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
                'agreed_rule_ids' => [$checkboxId],
                'rule_confirmation_phrases' => [$ruleId => 'wrong'],
            ]);
            $this->fail('Expected confirmation phrase validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
                'agreed_rule_ids' => [],
                'rule_confirmation_phrases' => [$ruleId => 'Respect everyone'],
            ]);
            $this->fail('Expected checkbox agreement validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
            'agreed_rule_ids' => [$checkboxId],
            'confirmation_phrase' => 'Ignored global phrase',
            'rule_confirmation_phrases' => [$ruleId => '  RESPECT everyone  '],
        ]);
        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->first();
        $this->assertSame('', $agreement->confirmation_phrase);
        $this->assertEqualsCanonicalizing([$ruleId, $checkboxId], json_decode($agreement->agreed_rule_ids, true));
        $this->assertSame(3, (int) $agreement->rules_version);
        $this->assertNotNull($agreement->accepted_at);
        $this->assertSame([$ruleId => 'RESPECT everyone'], json_decode($agreement->rule_confirmation_phrases, true));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());

        DB::table('event_community_rules')->where('id', $ruleId)->update(['confirmation_phrase' => 'Changed']);
        try {
            app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
            $this->fail('Expected stale confirmation phrase validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }
    }

    public function test_quiz_answers_are_required_and_checked_in_single_mode(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'phrase_mode' => 'SINGLE',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = $this->insertCommunityRule(null);
        DB::table('event_community_rules')->where('id', $ruleId)->update([
            'quiz_question' => 'Which action respects the site?',
            'quiz_options' => json_encode(['Read the rules', 'Ignore the rules']),
            'quiz_correct_answer' => 0,
        ]);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertSame(0, $requirements['community_rules']['rules'][0]['quiz_correct_answer']);
        $this->assertSame(['Read the rules', 'Ignore the rules'], $requirements['community_rules']['rules'][0]['quiz_options']);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
                'agreed_rule_ids' => [],
                'confirmation_phrase' => 'I agree',
                'quiz_answers' => [$ruleId => 1],
            ]);
            $this->fail('Expected wrong quiz answer validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey("community_rules.quiz_answers.$ruleId", $exception->errors());
        }

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
            'agreed_rule_ids' => [],
            'confirmation_phrase' => 'I agree',
            'quiz_answers' => [$ruleId => 0],
        ]);
        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->first();
        $this->assertSame([$ruleId], json_decode($agreement->agreed_rule_ids, true));
        $this->assertSame([$ruleId => 0], json_decode($agreement->quiz_answers, true));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());

        DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update([
            'quiz_answers' => json_encode((object) [$ruleId => 1]),
        ]);
        $this->expectException(ValidationException::class);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_quiz_replaces_the_per_rule_phrase_while_other_rules_keep_their_phrase(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'Global',
            'phrase_mode' => 'PER_RULE',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $quizRuleId = $this->insertCommunityRule(null);
        DB::table('event_community_rules')->where('id', $quizRuleId)->update([
            'quiz_question' => 'Which action respects the site?',
            'quiz_options' => json_encode(['Read the rules', 'Ignore the rules']),
            'quiz_correct_answer' => 0,
        ]);
        $phraseRuleId = $this->insertCommunityRule('Respect everyone');

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
                'agreed_rule_ids' => [],
                'rule_confirmation_phrases' => [$phraseRuleId => 'Respect everyone'],
                'quiz_answers' => [$quizRuleId => 1],
            ]);
            $this->fail('Expected wrong quiz answer validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey("community_rules.quiz_answers.$quizRuleId", $exception->errors());
        }

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
            'agreed_rule_ids' => [],
            'rule_confirmation_phrases' => [$phraseRuleId => 'Respect everyone'],
            'quiz_answers' => [$quizRuleId => 0],
        ]);
        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->first();
        $this->assertEqualsCanonicalizing(
            [$quizRuleId, $phraseRuleId],
            json_decode($agreement->agreed_rule_ids, true),
        );
        $this->assertSame([$quizRuleId => 0], json_decode($agreement->quiz_answers, true));
        $this->assertSame([$phraseRuleId => 'Respect everyone'], json_decode($agreement->rule_confirmation_phrases, true));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_group_only_quiz_is_required_only_for_group_orders(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'phrase_mode' => 'SINGLE',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = $this->insertCommunityRule(null, true);
        DB::table('event_community_rules')->where('id', $ruleId)->update([
            'quiz_question' => 'Which action respects the site?',
            'quiz_options' => json_encode(['Read the rules', 'Ignore the rules']),
            'quiz_correct_answer' => 0,
        ]);

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
            'agreed_rule_ids' => [],
            'confirmation_phrase' => 'I agree',
        ]);
        $this->assertSame([], json_decode(DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->value('quiz_answers'), true) ?? []);

        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $createdProducts = DB::table('attendees')->where('order_id', $this->orderId)->get(['short_id'])
            ->map(fn ($attendee) => new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(
                    product_price_id: $this->priceId,
                    ferry_sailings: ['OUTBOUND' => $this->sailingId],
                ),
                shortId: $attendee->short_id,
            ));

        try {
            DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
                $this->order(),
                $createdProducts,
                ['agreed_rule_ids' => [], 'confirmation_phrase' => 'I agree'],
            ));
            $this->fail('Expected group quiz answer validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey("community_rules.quiz_answers.$ruleId", $exception->errors());
        }

        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
            $this->order(),
            $createdProducts,
            ['agreed_rule_ids' => [], 'confirmation_phrase' => 'I agree', 'quiz_answers' => [$ruleId => 0]],
        ));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_group_only_rule_is_checkbox_only_in_per_rule_mode(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId, 'is_enabled' => true, 'confirmation_phrase' => 'Global',
            'phrase_mode' => 'PER_RULE', 'rules_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ruleId = $this->insertCommunityRule('Ignored', true);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertNull($requirements['community_rules']['rules'][0]['confirmation_phrase']);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $created = DB::table('attendees')->where('order_id', $this->orderId)->get(['short_id'])
            ->map(fn ($attendee) => new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(
                    product_price_id: $this->priceId,
                    ferry_sailings: ['OUTBOUND' => $this->sailingId],
                ),
                shortId: $attendee->short_id,
            ));

        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
            $this->order(), $created, ['agreed_rule_ids' => [$ruleId]],
        ));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());

        DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update(['agreed_rule_ids' => '[]']);
        $this->expectException(ValidationException::class);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_sailing_with_an_active_booking_cannot_be_deleted(): void
    {
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $this->orderId,
            'attendee_id' => $this->attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $this->sailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            app(FerryService::class)->deleteSailing($this->eventId, $this->sailingId);
            $this->fail('Expected active booking deletion guard');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sailing_id', $exception->errors());
        }

        $this->assertNull(DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('deleted_at'));
    }

    public function test_add_ons_do_not_take_ferry_seats(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 2]);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $addOnPriceId = $this->insertAddOn();
        $created = DB::table('attendees')->where('order_id', $this->orderId)->orderBy('id')->get()
            ->map(fn ($attendee) => new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(
                    product_price_id: (int) $attendee->product_price_id,
                    ferry_sailings: (int) $attendee->product_price_id === $addOnPriceId
                        ? null : ['OUTBOUND' => $this->sailingId],
                ),
                shortId: $attendee->short_id,
            ));

        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees($this->order(), $created, null));

        $this->assertSame(
            [$this->priceId, $this->priceId],
            DB::table('attendee_ferry_bookings')
                ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
                ->where('attendee_ferry_bookings.order_id', $this->orderId)
                ->pluck('attendees.product_price_id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    public function test_add_on_only_orders_skip_ferry_selection(): void
    {
        DB::table('attendees')->where('order_id', $this->orderId)->delete();
        DB::table('order_items')->where('order_id', $this->orderId)->delete();
        $addOnPriceId = $this->insertAddOn();
        $shortId = DB::table('attendees')->where('order_id', $this->orderId)->value('short_id');

        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees($this->order(), collect([
            new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(product_price_id: $addOnPriceId),
                shortId: $shortId,
            ),
        ]), null));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());

        $this->assertSame(0, DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->count());
        $this->assertSame(0, DB::table('ferry_waitlist_entries')->where('order_id', $this->orderId)->count());
    }

    private function insertAddOn(): int
    {
        $productId = $this->insertProduct(ProductType::TICKET->name);
        DB::table('products')->where('id', $productId)->update(['is_addon_only' => true]);
        $priceId = $this->insertPrice($productId, null);
        $this->insertOrderItem($this->orderId, $productId, $priceId, $this->occurrenceId, 1);
        $this->insertAttendee($this->orderId, $productId, $priceId, $this->occurrenceId);

        return $priceId;
    }

    private function saveRequirements(array $ferrySailings, ?array $communityRules = null, array $backups = [], array $refunds = []): void
    {
        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
            $this->order(),
            collect([new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(
                    product_price_id: $this->priceId,
                    ferry_sailings: $ferrySailings,
                    ferry_backup_sailings: $backups,
                    ferry_refund_if_not_running: $refunds,
                ),
                shortId: DB::table('attendees')->where('id', $this->attendeeId)->value('short_id'),
            )]),
            $communityRules,
        ));
    }

    private function order(): OrderDomainObject
    {
        return app(OrderRepositoryInterface::class)->findById($this->orderId);
    }

    private function insertCommunityRule(?string $phrase, bool $groupOnly = false): int
    {
        return DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'confirmation_phrase' => $phrase,
            'is_group_only' => $groupOnly,
            'is_active' => true,
            'sort_order' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSailing(int $capacity): int
    {
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId,
            'name' => 'Pier',
            'colour' => '#123456',
            'symbol' => 'circle',
            'sort_order' => 0,
            'is_tbc' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => now()->addDays(1),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => $capacity,
            'staff_hold' => 0,
            'price' => 0,
            'is_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createActiveBooking(string $status, ?\DateTimeInterface $reservedUntil = null): int
    {
        $orderId = $this->insertOrder($status, $reservedUntil ?? now()->addMinutes(15));
        DB::table('orders')->where('id', $orderId)->update([
            'payment_status' => $status === OrderStatus::COMPLETED->name ? 'PAYMENT_RECEIVED' : 'AWAITING_PAYMENT',
        ]);
        $this->insertOrderItem($orderId, $this->productId, $this->priceId, $this->occurrenceId, 1);
        $this->insertAttendee($orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $attendeeId = DB::table('attendees')->where('order_id', $orderId)->value('id');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $orderId,
            'attendee_id' => $attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $this->sailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

    private function insertWaitlistEntry(
        int $orderId,
        array $attendeeIds,
        string $status,
        int $position,
        string $preference = 'ANY_SINGLE_SEAT',
    ): int {
        $manageToken = 'manage-'.$orderId;

        return DB::table('ferry_waitlist_entries')->insertGetId([
            'event_id' => $this->eventId,
            'ferry_sailing_id' => $this->sailingId,
            'order_id' => $orderId,
            'attendee_ids' => json_encode($attendeeIds),
            'email' => 'guest@example.test',
            'token_hash' => hash('sha256', $manageToken),
            'manage_token_encrypted' => Crypt::encryptString($manageToken),
            'preference' => $preference,
            'status' => $status,
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertWaitlistOffer(
        int $entryId,
        string $token,
        int $heldSeats,
        \DateTimeInterface $expiresAt,
        array $attendeeIds = [],
    ): int {
        return DB::table('ferry_waitlist_offers')->insertGetId([
            'ferry_waitlist_entry_id' => $entryId,
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
            'held_seats' => $heldSeats,
            'attendee_ids' => json_encode($attendeeIds),
            'status' => 'OFFERED',
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
