<?php

namespace Tests\Unit\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\StripePaymentDomainObject;
use HiEvents\Enterprise\Seating\Services\Domain\SeatingEventLockService;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Exceptions\RefundRequestFailedException;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Attendee\DTO\PartialEditAttendeeDTO;
use HiEvents\Services\Application\Handlers\Attendee\PartialEditAttendeeHandler;
use HiEvents\Services\Application\Handlers\Order\GroupRefundOrderHandler;
use HiEvents\Services\Domain\Order\GroupRefundNotificationService;
use HiEvents\Services\Domain\Order\OfflineOrderRefundService;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Services\Domain\Order\RefundProcessingFeeService;
use HiEvents\Services\Domain\Payment\Stripe\StripePaymentIntentRefundService;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use HiEvents\Values\MoneyValue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;
use Mockery;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Refund;
use Stripe\StripeClient;
use Tests\TestCase;

class GroupRefundOrderHandlerTest extends TestCase
{
    private $requests;

    private $orders;

    private $attendees;

    private $attendeeHandler;

    private $offlineRefunds;

    private $notifications;

    private $stripeRefunds;

    private $stripeClients;

    private $logger;

    private $refundProcessingFees;

    private $order;

    private $handler;

    private ?object $stored = null;

    protected function setUp(): void
    {
        parent::setUp();

        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldReceive('transaction')->andReturnUsing(fn (callable $callback) => $callback());
        $this->requests = Mockery::mock(OrderRefundRequestRepository::class);
        $this->requests->shouldReceive('lockOrder')->andReturn((object) [
            'currency' => 'USD', 'total_gross' => '100.30', 'total_refunded' => '0.10', 'refund_status' => null,
        ]);
        $this->requests->shouldReceive('find')->andReturnUsing(fn () => $this->stored);
        $this->requests->shouldReceive('hasPending')->andReturn(false);
        $this->requests->shouldReceive('create')->andReturnUsing(function ($orderId, $requestId, $payload, $amount) {
            $this->stored = (object) ['payload' => json_encode($payload), 'amount_minor' => $amount, 'status' => 'PENDING'];
        });
        $this->requests->shouldReceive('complete')->andReturnUsing(function () {
            $this->stored->status = 'COMPLETED';
        });
        $this->requests->shouldReceive('releaseFerryBookings')->byDefault();

        $this->order = Mockery::mock(OrderDomainObject::class);
        $this->order->shouldReceive('getId')->andReturn(20);
        $this->order->shouldReceive('getEventId')->andReturn(10);
        $this->order->shouldReceive('getCurrency')->andReturn('USD');
        $this->order->shouldReceive('getRefundStatus')->andReturn(null);
        $this->order->shouldReceive('isOrderAwaitingOfflinePayment')->andReturn(false);
        $this->order->shouldReceive('isPaidOutsidePlatform')->andReturn(true)->byDefault();
        $this->orders = Mockery::mock(OrderRepositoryInterface::class);
        $this->orders->shouldReceive('loadRelation')->andReturnSelf();
        $this->orders->shouldReceive('findFirstWhere', 'findById')->andReturn($this->order);
        $this->attendees = Mockery::mock(AttendeeRepositoryInterface::class);
        $this->attendeeHandler = Mockery::mock(PartialEditAttendeeHandler::class);
        $this->offlineRefunds = Mockery::mock(OfflineOrderRefundService::class);
        $this->notifications = Mockery::mock(GroupRefundNotificationService::class);
        $this->stripeRefunds = Mockery::mock(StripePaymentIntentRefundService::class);
        $this->stripeClients = Mockery::mock(StripeClientFactory::class);
        $this->logger = Mockery::mock(LoggerInterface::class);
        $this->refundProcessingFees = Mockery::mock(RefundProcessingFeeService::class);
        $this->handler = new GroupRefundOrderHandler(
            $database,
            $this->orders,
            $this->attendees,
            $this->requests,
            $this->attendeeHandler,
            $this->offlineRefunds,
            $this->stripeRefunds,
            $this->stripeClients,
            $this->notifications,
            $this->logger,
            Mockery::mock(SeatingEventLockService::class)->shouldIgnoreMissing(),
            Mockery::mock(OrderCancelService::class)->shouldIgnoreMissing(),
            $this->refundProcessingFees,
        );
    }

    public function test_full_refund_uses_exact_remaining_amount_and_voids_only_selected_attendees(): void
    {
        $this->givenAttendees();
        $this->offlineRefunds->shouldReceive('refundOrder')->once()
            ->withArgs(fn ($order, MoneyValue $amount) => $amount->toMinorUnit() === 10020);
        $this->attendeeHandler->shouldReceive('handle')->once()
            ->withArgs(fn (PartialEditAttendeeDTO $dto) => $dto->attendee_id === 1 && $dto->status === 'CANCELLED');
        $this->notifications->shouldReceive('notify')->once()
            ->withArgs(fn ($order, $ids, MoneyValue $amount) => $ids === [1] && $amount->toMinorUnit() === 10020);

        $this->handler->handle(10, 20, $this->input());
        $this->handler->handle(10, 20, $this->input());
    }

    public function test_selected_attendees_must_belong_to_order_before_refund(): void
    {
        $this->givenAttendees();
        $this->offlineRefunds->shouldNotReceive('refundOrder');
        $input = $this->input();
        $input['attendee_ids'] = [999];
        $this->expectException(ValidationException::class);
        $this->handler->handle(10, 20, $input);
    }

    public function test_void_all_cancels_each_active_ticket_without_notifying_when_disabled(): void
    {
        $this->givenAttendees();
        $this->offlineRefunds->shouldReceive('refundOrder')->once();
        $this->attendeeHandler->shouldReceive('handle')->twice();
        $this->requests->shouldReceive('releaseFerryBookings')->once()->with(20, [1, 2]);
        $this->notifications->shouldNotReceive('notify');
        $input = $this->input();
        $input['ticket_action'] = 'VOID_ALL';
        $input['attendee_ids'] = [];
        $input['notify_buyer'] = false;
        $this->handler->handle(10, 20, $input);
    }

    public function test_keep_valid_does_not_cancel_any_ticket(): void
    {
        $this->offlineRefunds->shouldReceive('refundOrder')->once();
        $this->attendeeHandler->shouldNotReceive('handle');
        $this->requests->shouldReceive('releaseFerryBookings')->once()->with(20, []);
        $this->notifications->shouldNotReceive('notify');
        $input = $this->input();
        $input['ticket_action'] = 'KEEP_VALID';
        $input['attendee_ids'] = [];
        $input['notify_buyer'] = false;
        $this->handler->handle(10, 20, $input);
    }

    public function test_full_refund_rejects_an_inexact_entered_amount(): void
    {
        $input = $this->input();
        $input['amount'] = '100.19';
        $this->offlineRefunds->shouldNotReceive('refundOrder');
        $this->expectException(ValidationException::class);
        $this->handler->handle(10, 20, $input);
    }

    public function test_full_refund_excludes_processing_fee_when_requested(): void
    {
        $this->refundProcessingFees->shouldReceive('forOrder')->once()->with($this->order)->andReturn(3.0);
        $input = $this->input();
        $input['include_processing_fee'] = false;
        $input['ticket_action'] = 'KEEP_VALID';
        $input['attendee_ids'] = [];
        $input['notify_buyer'] = false;
        $this->offlineRefunds->shouldReceive('refundOrder')->once()
            ->withArgs(fn ($order, MoneyValue $amount) => $amount->toMinorUnit() === 9720);

        $this->handler->handle(10, 20, $input);
        $this->assertSame(9720, $this->stored->amount_minor);
    }

    public function test_pending_stripe_refund_waits_for_success_before_voiding_or_notifying(): void
    {
        $this->givenAttendees();
        $payment = Mockery::mock(StripePaymentDomainObject::class);
        $payment->shouldReceive('getStripePlatformEnum')->andReturn(null);
        $this->order->shouldReceive('isPaidOutsidePlatform')->andReturn(false);
        $this->order->shouldReceive('getStripePayment')->andReturn($payment);
        $this->stripeClients->shouldReceive('createForPlatform')->andReturn(Mockery::mock(StripeClient::class));
        $this->stripeRefunds->shouldReceive('refundPayment')->once()->andReturn(Refund::constructFrom([
            'id' => 're_pending', 'status' => 'pending',
        ]));
        $this->orders->shouldReceive('updateFromArray')->once();
        $voided = false;
        $notified = false;
        $this->attendeeHandler->shouldReceive('handle')->once()->andReturnUsing(function () use (&$voided) {
            $voided = true;

            return new AttendeeDomainObject;
        });
        $this->notifications->shouldReceive('notify')->once()->andReturnUsing(function () use (&$notified) {
            $notified = true;
        });

        $this->handler->handle(10, 20, $this->input());
        $this->assertFalse($voided);
        $this->assertFalse($notified);
        $this->assertSame('PENDING', $this->stored->status);

        $this->handler->handleStripeResult($this->order, $this->input()['request_id'], true);
        $this->assertTrue($voided);
        $this->assertTrue($notified);
        $this->assertSame('COMPLETED', $this->stored->status);
    }

    public function test_void_all_uses_original_ticket_snapshot_after_pending_refund_succeeds(): void
    {
        $current = collect([
            (new AttendeeDomainObject)->setId(1)->setStatus('ACTIVE'),
            (new AttendeeDomainObject)->setId(2)->setStatus('ACTIVE'),
        ]);
        $this->attendees->shouldReceive('findWhere')->andReturnUsing(function () use (&$current) {
            return $current;
        });
        $payment = Mockery::mock(StripePaymentDomainObject::class);
        $payment->shouldReceive('getStripePlatformEnum')->andReturn(null);
        $this->order->shouldReceive('isPaidOutsidePlatform')->andReturn(false);
        $this->order->shouldReceive('getStripePayment')->andReturn($payment);
        $this->stripeClients->shouldReceive('createForPlatform')->andReturn(Mockery::mock(StripeClient::class));
        $this->stripeRefunds->shouldReceive('refundPayment')->once()->andReturn(Refund::constructFrom([
            'id' => 're_pending', 'status' => 'pending',
        ]));
        $this->orders->shouldReceive('updateFromArray')->once();
        $this->attendeeHandler->shouldReceive('handle')->once()
            ->withArgs(fn (PartialEditAttendeeDTO $dto) => $dto->attendee_id === 2);
        $this->requests->shouldReceive('releaseFerryBookings')->once()->with(20, [1, 2]);
        $this->notifications->shouldReceive('notify')->once()
            ->withArgs(fn ($order, $ids) => $ids === [1, 2]);
        $input = $this->input();
        $input['ticket_action'] = 'VOID_ALL';
        $input['attendee_ids'] = [];

        $this->handler->handle(10, 20, $input);
        $current = collect([
            (new AttendeeDomainObject)->setId(1)->setStatus('CANCELLED'),
            (new AttendeeDomainObject)->setId(2)->setStatus('ACTIVE'),
            (new AttendeeDomainObject)->setId(3)->setStatus('ACTIVE'),
        ]);
        $this->handler->handleStripeResult($this->order, $input['request_id'], true);
    }

    public function test_lost_stripe_response_retries_the_same_request_without_another_request_record(): void
    {
        $payment = Mockery::mock(StripePaymentDomainObject::class);
        $payment->shouldReceive('getStripePlatformEnum')->andReturn(null);
        $this->order->shouldReceive('isPaidOutsidePlatform')->andReturn(false);
        $this->order->shouldReceive('getStripePayment')->andReturn($payment);
        $this->stripeClients->shouldReceive('createForPlatform')->andReturn(Mockery::mock(StripeClient::class));
        $calls = 0;
        $this->stripeRefunds->shouldReceive('refundPayment')->twice()
            ->andReturnUsing(function (...$args) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    throw new ApiConnectionException('Connection lost');
                }

                return Refund::constructFrom(['id' => 're_pending', 'status' => 'pending']);
            });
        $this->orders->shouldReceive('updateFromArray')->once();
        $input = $this->input();
        $input['ticket_action'] = 'KEEP_VALID';
        $input['attendee_ids'] = [];
        $input['notify_buyer'] = false;

        try {
            $this->handler->handle(10, 20, $input);
            $this->fail('Expected the connection error');
        } catch (ApiConnectionException) {
            $this->assertSame('PENDING', $this->stored->status);
        }
        $stored = $this->stored;
        $this->handler->handle(10, 20, $input);
        $this->assertSame($stored, $this->stored);
        $this->assertSame(2, $calls);
    }

    public function test_database_failure_after_stripe_success_keeps_request_for_retry(): void
    {
        $payment = Mockery::mock(StripePaymentDomainObject::class);
        $payment->shouldReceive('getStripePlatformEnum')->andReturn(null);
        $this->order->shouldReceive('isPaidOutsidePlatform')->andReturn(false);
        $this->order->shouldReceive('getStripePayment')->andReturn($payment);
        $this->stripeClients->shouldReceive('createForPlatform')->andReturn(Mockery::mock(StripeClient::class));
        $this->stripeRefunds->shouldReceive('refundPayment')->twice()
            ->andReturn(Refund::constructFrom(['id' => 're_succeeded', 'status' => 'succeeded']));
        $updates = 0;
        $this->orders->shouldReceive('updateFromArray')->twice()->andReturnUsing(function () use (&$updates) {
            if (++$updates === 1) {
                throw new \RuntimeException('Database write failed');
            }

            return $this->order;
        });
        $this->logger->shouldReceive('error')->once();
        $input = $this->input();
        $input['ticket_action'] = 'KEEP_VALID';
        $input['attendee_ids'] = [];
        $input['notify_buyer'] = false;

        try {
            $this->handler->handle(10, 20, $input);
            $this->fail('Expected the refund error');
        } catch (RefundNotPossibleException $exception) {
            $this->assertStringContainsString('same request ID', $exception->getMessage());
            $this->assertSame('PENDING', $this->stored->status);
        }
        $stored = $this->stored;
        $this->handler->handle(10, 20, $input);
        $this->assertSame($stored, $this->stored);
        $this->assertSame(2, $updates);
    }

    public function test_definite_stripe_rejection_marks_the_request_failed(): void
    {
        $payment = Mockery::mock(StripePaymentDomainObject::class);
        $payment->shouldReceive('getStripePlatformEnum')->andReturn(null);
        $this->order->shouldReceive('isPaidOutsidePlatform')->andReturn(false);
        $this->order->shouldReceive('getStripePayment')->andReturn($payment);
        $this->stripeClients->shouldReceive('createForPlatform')->andReturn(Mockery::mock(StripeClient::class));
        $this->stripeRefunds->shouldReceive('refundPayment')->once()->andThrow(InvalidRequestException::factory('Declined', 400));
        $this->requests->shouldReceive('fail')->once()->andReturnUsing(function () {
            $this->stored->status = 'FAILED';

            return true;
        });
        $this->orders->shouldReceive('updateFromArray')->once();
        $input = $this->input();
        $input['ticket_action'] = 'KEEP_VALID';
        $input['attendee_ids'] = [];
        $input['notify_buyer'] = false;

        try {
            $this->handler->handle(10, 20, $input);
            $this->fail('Expected the terminal refund error');
        } catch (RefundRequestFailedException) {
            $this->assertSame('FAILED', $this->stored->status);
        }
        $this->expectException(RefundRequestFailedException::class);
        $this->handler->handle(10, 20, $input);
    }

    private function givenAttendees(): void
    {
        $this->attendees->shouldReceive('findWhere')->andReturn(collect([
            (new AttendeeDomainObject)->setId(1)->setStatus('ACTIVE'),
            (new AttendeeDomainObject)->setId(2)->setStatus('ACTIVE'),
        ]));
    }

    private function input(): array
    {
        return [
            'request_id' => '9bf7bcdb-505d-4cbb-859c-82dbf347bb6e',
            'refund_type' => 'FULL',
            'ticket_action' => 'VOID_SELECTED',
            'attendee_ids' => [1],
            'notify_buyer' => true,
        ];
    }
}
