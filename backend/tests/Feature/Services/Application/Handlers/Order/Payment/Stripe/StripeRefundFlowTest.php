<?php

namespace Tests\Feature\Services\Application\Handlers\Order\Payment\Stripe;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderRefundStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Jobs\Ferry\RefundCancelledProvisionalFerryJob;
use HiEvents\Mail\Ferry\ProvisionalFerrySailingMail;
use HiEvents\Mail\Order\GroupAttendeeCancelledMail;
use HiEvents\Mail\Order\GroupOrderRefundSummaryMail;
use HiEvents\Mail\Order\OrderRefunded;
use HiEvents\Models\User;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\CancelOrderHandler;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsCancellationService;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use HiEvents\Services\Domain\Payment\Stripe\EventHandlers\ChargeRefundUpdatedHandler;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Refund;
use Stripe\Service\RefundService;
use Stripe\StripeClient;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class StripeRefundFlowTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private const PAYMENT_INTENT_ID = 'pi_refund_flow';

    private int $orderId;

    private RefundService $stripeRefunds;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        DB::table('event_settings')->insert(['event_id' => $this->eventId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('event_statistics')->insert([
            'event_id' => $this->eventId,
            'sales_total_gross' => 40,
            'sales_total_before_additions' => 40,
            'created_at' => now(),
        ]);

        $occurrenceId = $this->insertOccurrence(daysAhead: 10);
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null, price: 20.00);

        $this->orderId = $this->insertOrder(OrderStatus::COMPLETED->name);
        DB::table('orders')->where('id', $this->orderId)->update([
            'email' => 'buyer@example.test',
            'first_name' => 'Robin',
            'last_name' => 'Buyer',
            'locale' => 'en',
            'total_gross' => 40,
            'total_before_additions' => 40,
            'total_refunded' => 0,
            'payment_provider' => PaymentProviders::STRIPE->name,
            'payment_status' => OrderPaymentStatus::PAYMENT_RECEIVED->name,
        ]);
        $orderItemId = $this->insertOrderItem($this->orderId, $productId, $priceId, $occurrenceId, 2);
        DB::table('order_items')->where('id', $orderItemId)->update(['price' => 20, 'total_before_additions' => 40, 'total_gross' => 40]);

        DB::table('stripe_payments')->insert([
            'order_id' => $this->orderId,
            'payment_intent_id' => self::PAYMENT_INTENT_ID,
            'connected_account_id' => 'acct_refund_flow',
            'currency' => 'USD',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->stripeRefunds = $this->fakeStripeRefunds();

        $stripeClient = Mockery::mock(StripeClient::class);
        $stripeClient->shouldReceive('getService')->with('refunds')->andReturn($this->stripeRefunds);

        $stripeClientFactory = Mockery::mock(StripeClientFactory::class);
        $stripeClientFactory->shouldReceive('createForPlatform')->andReturn($stripeClient);
        $this->app->instance(StripeClientFactory::class, $stripeClientFactory);
    }

    public function test_two_identical_partial_refunds_both_go_through_and_the_order_totals_add_up(): void
    {
        $this->refund(20)->assertOk();
        $this->assertOrder(OrderRefundStatus::REFUND_PENDING, totalRefunded: 0.0);

        $this->stripeSends('re_1', 'pending');
        $this->stripeSends('re_1', 'succeeded');
        $this->assertOrder(OrderRefundStatus::PARTIALLY_REFUNDED, totalRefunded: 20.0);

        $this->refund(20)->assertOk();
        $this->assertSame(['re_1', 're_2'], $this->createdRefundIds());
        $this->assertSame([2000, 2000], array_column($this->stripeRefunds->created, 'amount'));
        $this->assertOrder(OrderRefundStatus::REFUND_PENDING, totalRefunded: 20.0);

        $this->stripeSends('re_2', 'succeeded');

        $this->assertOrder(OrderRefundStatus::REFUNDED, totalRefunded: 40.0);
        $this->assertSame(['re_1', 're_2'], DB::table('order_refunds')->where('order_id', $this->orderId)->orderBy('id')->pluck('refund_id')->all());
        $this->assertEquals(40.0, (float) DB::table('event_statistics')->where('event_id', $this->eventId)->value('total_refunded'));
        $this->assertEquals(0.0, (float) DB::table('event_statistics')->where('event_id', $this->eventId)->value('sales_total_gross'));
        $this->assertRefundEmailsSent([2000, 2000]);
    }

    public function test_a_retry_after_stripe_created_the_refund_but_the_response_was_lost_is_deduplicated(): void
    {
        $this->stripeRefunds->loseNextResponse = true;

        $this->refund(20)->assertUnprocessable();
        $this->assertOrder(null, totalRefunded: 0.0);

        $this->refund(20)->assertOk();

        $this->assertSame(['re_1'], $this->createdRefundIds());
        $this->assertOrder(OrderRefundStatus::REFUND_PENDING, totalRefunded: 0.0);

        $this->stripeSends('re_1', 'succeeded');

        $this->assertOrder(OrderRefundStatus::PARTIALLY_REFUNDED, totalRefunded: 20.0);
        $this->assertRefundEmailsSent([2000]);
    }

    public function test_a_pending_refund_stays_pending_and_blocks_a_second_refund(): void
    {
        $this->refund(20)->assertOk();

        $this->stripeSends('re_1', 'pending', pendingReason: 'insufficient_funds');

        $this->assertOrder(OrderRefundStatus::REFUND_PENDING, totalRefunded: 0.0);
        $this->assertSame(0, DB::table('order_refunds')->where('order_id', $this->orderId)->count());

        $this->refund(10)->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->assertSame(['re_1'], $this->createdRefundIds());
        $this->assertOrder(OrderRefundStatus::REFUND_PENDING, totalRefunded: 0.0);
        $this->assertRefundEmailsSent([]);

        $this->stripeSends('re_1', 'succeeded');

        $this->assertOrder(OrderRefundStatus::PARTIALLY_REFUNDED, totalRefunded: 20.0);
        $this->assertRefundEmailsSent([2000]);
    }

    public function test_a_refund_that_fails_after_pending_is_failed_and_the_buyer_is_not_told_it_was_refunded(): void
    {
        $this->refund(20)->assertOk();

        $this->stripeSends('re_1', 'pending');
        $this->stripeSends('re_1', 'failed');

        $this->assertOrder(OrderRefundStatus::REFUND_FAILED, totalRefunded: 0.0);
        $this->assertEquals(0.0, (float) DB::table('event_statistics')->where('event_id', $this->eventId)->value('total_refunded'));
        $this->assertRefundEmailsSent([]);
    }

    public function test_retrying_a_failed_refund_for_the_same_amount_creates_a_new_refund(): void
    {
        $this->refund(20)->assertOk();
        $this->stripeSends('re_1', 'failed');
        $this->assertOrder(OrderRefundStatus::REFUND_FAILED, totalRefunded: 0.0);

        $this->refund(20)->assertOk();

        $this->assertSame(['re_1', 're_2'], $this->createdRefundIds());
        $this->assertOrder(OrderRefundStatus::REFUND_PENDING, totalRefunded: 0.0);

        $this->stripeSends('re_2', 'succeeded');

        $this->assertOrder(OrderRefundStatus::PARTIALLY_REFUNDED, totalRefunded: 20.0);
        $this->assertRefundEmailsSent([2000]);
    }

    public function test_the_buyer_is_emailed_once_when_stripe_reports_the_same_success_twice(): void
    {
        $this->refund(20)->assertOk();

        $this->stripeSends('re_1', 'succeeded');
        $this->stripeSends('re_1', 'succeeded');

        $this->assertOrder(OrderRefundStatus::PARTIALLY_REFUNDED, totalRefunded: 20.0);
        $this->assertSame(1, DB::table('order_refunds')->where('order_id', $this->orderId)->count());
        $this->assertRefundEmailsSent([2000]);
    }

    public function test_the_buyer_is_not_emailed_when_the_organizer_turned_the_notification_off(): void
    {
        $this->refund(20, notifyBuyer: false)->assertOk();

        $this->stripeSends('re_1', 'succeeded');

        $this->assertOrder(OrderRefundStatus::PARTIALLY_REFUNDED, totalRefunded: 20.0);
        $this->assertRefundEmailsSent([]);
    }

    public function test_cancellation_with_pending_stripe_refund_notifies_group_only_after_success(): void
    {
        $this->insertGroupAttendees();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->cancelWithRefund()->assertOk()->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.refund_status', 'REFUND_PENDING');
        Mail::assertNothingQueued();
        $this->stripeSends('re_1', 'pending');
        Mail::assertNothingQueued();
        $this->stripeSends('re_1', 'succeeded');
        $this->stripeSends('re_1', 'succeeded');

        Mail::assertQueued(GroupOrderRefundSummaryMail::class, 1);
        Mail::assertQueued(GroupAttendeeCancelledMail::class, 2);
        $this->assertOrder(OrderRefundStatus::REFUNDED, 40);
    }

    public function test_cancel_response_preserves_the_actual_order_status(): void
    {
        $order = app(OrderRepositoryInterface::class)->findById($this->orderId);
        $order->setStatus('COMPLETED')->setRefundStatus('REFUND_PENDING');
        $handler = Mockery::mock(CancelOrderHandler::class);
        $handler->shouldReceive('handle')->once()->andReturn($order);
        $this->app->instance(CancelOrderHandler::class, $handler);

        $this->cancelWithRefund()->assertOk()->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonPath('data.refund_status', 'REFUND_PENDING');
    }

    public function test_cancellation_with_failed_stripe_refund_does_not_send_refund_notifications(): void
    {
        $this->insertGroupAttendees();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->cancelWithRefund()->assertOk()->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.refund_status', 'REFUND_PENDING');
        $this->stripeSends('re_1', 'failed');

        Mail::assertNothingQueued();
        $this->assertSame('CANCELLED', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $this->assertOrder(OrderRefundStatus::REFUND_FAILED, 0);
        $this->cancelWithRefund()->assertOk()->assertJsonPath('data.refund_status', 'REFUND_PENDING');
        $this->assertSame(['re_1', 're_2'], $this->createdRefundIds());
        $this->stripeSends('re_2', 'succeeded');
        Mail::assertQueued(GroupOrderRefundSummaryMail::class, 1);
        Mail::assertQueued(GroupAttendeeCancelledMail::class, 2);
    }

    public function test_terminal_stripe_rejection_marks_refund_failed(): void
    {
        $this->stripeRefunds->rejectWithStatus = 400;
        $this->groupRefund()->assertUnprocessable()->assertJsonPath('error_code', 'REFUND_REQUEST_FAILED');

        $this->assertOrder(OrderRefundStatus::REFUND_FAILED, 0);
        $this->assertSame('FAILED', DB::table('order_refund_requests')->where('order_id', $this->orderId)->value('status'));
        Mail::assertNothingQueued();
    }

    public function test_terminal_stripe_rejection_rolls_back_cancellation_and_marks_refund_failed(): void
    {
        $this->insertGroupAttendees();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->stripeRefunds->rejectWithStatus = 400;
        $this->cancelWithRefund()->assertUnprocessable()->assertJsonPath('error_code', 'REFUND_REQUEST_FAILED');

        $this->assertSame('COMPLETED', DB::table('orders')->where('id', $this->orderId)->value('status'));
        $this->assertSame(['ACTIVE', 'ACTIVE'], DB::table('attendees')->where('order_id', $this->orderId)->pluck('status')->all());
        $this->assertOrder(OrderRefundStatus::REFUND_FAILED, 0);
        $this->assertSame('FAILED', DB::table('order_refund_requests')->where('order_id', $this->orderId)->value('status'));
        Mail::assertNothingQueued();
    }

    public function test_ambiguous_stripe_errors_keep_refund_request_pending(): void
    {
        foreach ([409, 429] as $status) {
            $this->stripeRefunds->rejectWithStatus = $status;
            $this->groupRefund()->assertUnprocessable();
            $this->assertSame('PENDING', DB::table('order_refund_requests')->where('order_id', $this->orderId)->value('status'));
            $this->assertOrder(null, 0);
        }
        Mail::assertNothingQueued();
    }

    public function test_cancellation_retries_a_lost_stripe_response_using_the_same_request(): void
    {
        $this->insertGroupAttendees();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->stripeRefunds->loseNextResponse = true;
        $this->cancelWithRefund()->assertUnprocessable();
        $this->assertSame('COMPLETED', DB::table('orders')->where('id', $this->orderId)->value('status'));
        Mail::assertNothingQueued();
        $this->cancelWithRefund()->assertOk()->assertJsonPath('data.refund_status', 'REFUND_PENDING');
        $this->assertSame(['re_1'], $this->createdRefundIds());
        $this->stripeSends('re_1', 'succeeded');
        Mail::assertQueued(GroupOrderRefundSummaryMail::class, 1);
        Mail::assertQueued(GroupAttendeeCancelledMail::class, 2);
    }

    public function test_offline_cancellation_refund_sends_group_notifications_after_completion(): void
    {
        $this->insertGroupAttendees();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        DB::table('orders')->where('id', $this->orderId)->update(['payment_provider' => 'OFFLINE']);
        $this->cancelWithRefund()->assertOk()->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.refund_status', 'REFUNDED');
        Mail::assertQueued(GroupOrderRefundSummaryMail::class, 1);
        Mail::assertQueued(GroupAttendeeCancelledMail::class, 2);
    }

    public function test_group_refund_fallbacks_are_submitted_once_for_a_stripe_order(): void
    {
        Queue::fake();
        Event::fake();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->app->instance(EventStatisticsRefundService::class, Mockery::mock(EventStatisticsRefundService::class)->shouldIgnoreMissing());
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        $waitlist = Mockery::mock(FerryWaitlistService::class);
        $waitlist->shouldReceive('processAvailableSeats')->zeroOrMoreTimes();
        $this->app->instance(FerryWaitlistService::class, $waitlist);

        $this->insertGroupAttendees();
        $attendeeIds = DB::table('attendees')->where('order_id', $this->orderId)->orderBy('id')->pluck('id')->all();
        DB::table('attendees')->whereIn('id', $attendeeIds)->update(['email' => null]);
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
        $sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => now()->addDays(1),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => 10,
            'staff_hold' => 0,
            'price' => 0,
            'is_hidden' => false,
            'min_passengers' => 3,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
            'include_processing_fee_on_refund' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ($attendeeIds as $attendeeId) {
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId,
                'order_id' => $this->orderId,
                'attendee_id' => $attendeeId,
                'direction' => 'OUTBOUND',
                'ferry_sailing_id' => $sailingId,
                'provisional_sailing_id' => $sailingId,
                'refund_if_not_running' => true,
                'price' => 0,
                'status' => 'CONFIRMED',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        app(ProvisionalFerrySailingService::class)->cancel($this->eventId, $sailingId);
        $tokens = DB::table('ferry_provisional_action_tokens')->where('action', 'REQUEST_REFUND')->orderBy('id')->get();
        $this->assertCount(2, $tokens);
        Queue::assertPushed(RefundCancelledProvisionalFerryJob::class, 1);
        app(ProvisionalFerrySailingService::class)->processAutomaticRefund((int) $tokens[0]->id);

        $refundRequest = DB::table('order_refund_requests')->where('order_id', $this->orderId)->first();
        $this->assertNotNull($refundRequest);
        $this->assertSame($attendeeIds, json_decode($refundRequest->payload, true)['affected_attendee_ids']);
        $this->assertSame(4000, (int) $refundRequest->amount_minor);
        $this->assertSame([4000], array_map(fn (Refund $refund) => (int) $refund->amount, $this->stripeRefunds->created));
        $this->assertSame('REFUND_PENDING', DB::table('orders')->where('id', $this->orderId)->value('refund_status'));

        $this->stripeSends('re_1', 'succeeded');

        $this->assertSame(
            ['CANCELLED', 'CANCELLED'],
            DB::table('attendees')->whereIn('id', $attendeeIds)->orderBy('id')->pluck('status')->all(),
        );
        $this->assertSame(1, DB::table('order_refunds')->where('order_id', $this->orderId)->count());
        $this->assertEquals(40, (float) DB::table('order_refunds')->where('order_id', $this->orderId)->value('amount'));
        Mail::assertQueued(ProvisionalFerrySailingMail::class, 1);
    }

    public function test_cancellation_refund_with_notification_disabled_sends_no_mail(): void
    {
        $this->insertGroupAttendees();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->cancelWithRefund(false)->assertOk();
        $this->stripeSends('re_1', 'succeeded');
        Mail::assertNothingQueued();
    }

    private function insertGroupAttendees(): void
    {
        $item = DB::table('order_items')->where('order_id', $this->orderId)->first();
        DB::table('product_prices')->where('id', $item->product_price_id)->update(['quantity_sold' => 2]);
        $this->insertAttendee($this->orderId, $item->product_id, $item->product_price_id, $item->event_occurrence_id);
        $this->insertAttendee($this->orderId, $item->product_id, $item->product_price_id, $item->event_occurrence_id);
    }

    private function cancelWithRefund(bool $notify = true): TestResponse
    {
        $this->app['tymon.jwt']->unsetToken();

        return $this->postJson("/events/{$this->eventId}/orders/{$this->orderId}/cancel", [
            'refund' => true, 'notify_buyer' => $notify,
        ], ['Authorization' => 'Bearer '.JWTAuth::claims(['account_id' => $this->accountId])->fromUser(User::find($this->userId))]);
    }

    private function refund(float $amount, bool $notifyBuyer = true): TestResponse
    {
        $this->app['tymon.jwt']->unsetToken();

        return $this->postJson("/events/{$this->eventId}/orders/{$this->orderId}/refund", [
            'amount' => $amount,
            'notify_buyer' => $notifyBuyer,
            'cancel_order' => false,
        ], ['Authorization' => 'Bearer '.JWTAuth::claims(['account_id' => $this->accountId])->fromUser(User::find($this->userId))]);
    }

    private function groupRefund(): TestResponse
    {
        $this->app['tymon.jwt']->unsetToken();

        return $this->postJson("/events/{$this->eventId}/orders/{$this->orderId}/refund", [
            'refund_type' => 'PARTIAL',
            'ticket_action' => 'KEEP_VALID',
            'amount' => 20,
            'request_id' => 'd76ed1e3-1f62-48cc-9a9d-cd09b2d8e6e3',
        ], ['Authorization' => 'Bearer '.JWTAuth::claims(['account_id' => $this->accountId])->fromUser(User::find($this->userId))]);
    }

    private function stripeSends(string $refundId, string $status, ?string $pendingReason = null): void
    {
        $created = collect($this->stripeRefunds->created)->firstWhere('id', $refundId);

        app(ChargeRefundUpdatedHandler::class)->handleEvent(Refund::constructFrom(array_merge($created->toArray(), [
            'status' => $status,
            'pending_reason' => $pendingReason,
        ])));
    }

    private function assertOrder(?OrderRefundStatus $refundStatus, float $totalRefunded): void
    {
        $order = DB::table('orders')->where('id', $this->orderId)->first();

        $this->assertSame($refundStatus?->name, $order->refund_status);
        $this->assertEquals($totalRefunded, (float) $order->total_refunded);
    }

    private function createdRefundIds(): array
    {
        return array_column($this->stripeRefunds->created, 'id');
    }

    private function assertRefundEmailsSent(array $amountsInMinorUnits): void
    {
        $sent = Mail::queued(OrderRefunded::class)
            ->map(function (OrderRefunded $mail) {
                $this->assertTrue($mail->hasTo('buyer@example.test'));

                return $mail->content()->with['refundAmount']->toMinorUnit();
            })
            ->values()
            ->all();

        $this->assertSame($amountsInMinorUnits, $sent);
    }

    private function fakeStripeRefunds(): RefundService
    {
        return new class(Mockery::mock(StripeClient::class)) extends RefundService
        {
            public array $created = [];

            public bool $loseNextResponse = false;

            public ?int $rejectWithStatus = null;

            private array $responsesByIdempotencyKey = [];

            public function create($params = null, $opts = null)
            {
                if ($this->rejectWithStatus !== null) {
                    throw InvalidRequestException::factory('Stripe rejected the request', $this->rejectWithStatus);
                }
                $key = $opts['idempotency_key'];

                if (isset($this->responsesByIdempotencyKey[$key])) {
                    if ($this->responsesByIdempotencyKey[$key]['params'] !== $params) {
                        throw IdempotencyException::factory('Keys for idempotent requests can only be used with the same parameters they were first used with.');
                    }

                    return $this->responsesByIdempotencyKey[$key]['refund'];
                }

                $refund = Refund::constructFrom([
                    'id' => 're_'.(count($this->created) + 1),
                    'object' => 'refund',
                    'amount' => $params['amount'],
                    'currency' => 'usd',
                    'payment_intent' => $params['payment_intent'],
                    'status' => 'pending',
                    'metadata' => $params['metadata'] ?? [],
                ]);

                $this->responsesByIdempotencyKey[$key] = ['params' => $params, 'refund' => $refund];
                $this->created[] = $refund;

                if ($this->loseNextResponse) {
                    $this->loseNextResponse = false;

                    throw ApiConnectionException::factory('Request timed out');
                }

                return $refund;
            }
        };
    }
}
