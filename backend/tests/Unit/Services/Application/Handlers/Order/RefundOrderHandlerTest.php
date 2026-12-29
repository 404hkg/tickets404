<?php

namespace Tests\Unit\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Order\DTO\RefundOrderDTO;
use HiEvents\Services\Application\Handlers\Order\Payment\Offline\RefundOfflineOrderHandler;
use HiEvents\Services\Application\Handlers\Order\Payment\Stripe\RefundOrderHandler as RefundStripeOrderHandler;
use HiEvents\Services\Application\Handlers\Order\RefundOrderHandler;
use HiEvents\Services\Domain\Order\RefundProcessingFeeService;
use Illuminate\Database\DatabaseManager;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Tests\TestCase;

class RefundOrderHandlerTest extends TestCase
{
    private const EVENT_ID = 10;

    private const ORDER_ID = 20;

    private OrderRepositoryInterface|MockInterface $orderRepository;

    private RefundStripeOrderHandler|MockInterface $refundStripeOrderHandler;

    private RefundOfflineOrderHandler|MockInterface $refundOfflineOrderHandler;

    private RefundProcessingFeeService|MockInterface $refundProcessingFeeService;

    private RefundOrderHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orderRepository = Mockery::mock(OrderRepositoryInterface::class);
        $this->refundStripeOrderHandler = Mockery::mock(RefundStripeOrderHandler::class);
        $this->refundOfflineOrderHandler = Mockery::mock(RefundOfflineOrderHandler::class);
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldReceive('transaction')->andReturnUsing(fn (callable $callback) => $callback());
        $requests = Mockery::mock(OrderRefundRequestRepository::class);
        $requests->shouldReceive('lockOrder')->andReturn((object) [
            'currency' => 'USD', 'total_gross' => '100', 'total_refunded' => '0',
        ]);
        $requests->shouldReceive('hasPending')->andReturn(false);
        $requests->shouldReceive('clearFerryValidity');
        $this->refundProcessingFeeService = Mockery::mock(RefundProcessingFeeService::class);

        $this->handler = new RefundOrderHandler(
            $this->orderRepository,
            $this->refundStripeOrderHandler,
            $this->refundOfflineOrderHandler,
            $database,
            $requests,
            $this->refundProcessingFeeService,
        );
    }

    public function test_an_offline_order_is_refunded_by_the_offline_handler(): void
    {
        $this->givenOrderIsFound(PaymentProviders::OFFLINE->name);
        $refundedOrder = new OrderDomainObject;

        $dto = $this->givenDTO();
        $this->refundOfflineOrderHandler->shouldReceive('handle')->once()->with($dto)->andReturn($refundedOrder);
        $this->refundStripeOrderHandler->shouldNotReceive('handle');

        $this->assertSame($refundedOrder, $this->handler->handle($dto));
    }

    public function test_a_stripe_order_is_refunded_by_the_stripe_handler(): void
    {
        $this->givenOrderIsFound(PaymentProviders::STRIPE->name);
        $refundedOrder = new OrderDomainObject;

        $dto = $this->givenDTO();
        $this->refundStripeOrderHandler->shouldReceive('handle')->once()->with($dto)->andReturn($refundedOrder);
        $this->refundOfflineOrderHandler->shouldNotReceive('handle');

        $this->assertSame($refundedOrder, $this->handler->handle($dto));
    }

    public function test_a_manually_created_order_is_refunded_by_the_offline_handler(): void
    {
        $this->givenOrderIsFound(null, isManuallyCreated: true);
        $refundedOrder = new OrderDomainObject;

        $dto = $this->givenDTO();
        $this->refundOfflineOrderHandler->shouldReceive('handle')->once()->with($dto)->andReturn($refundedOrder);
        $this->refundStripeOrderHandler->shouldNotReceive('handle');

        $this->assertSame($refundedOrder, $this->handler->handle($dto));
    }

    public function test_a_missing_order_throws_a_not_found_exception(): void
    {
        $this->orderRepository->shouldReceive('findFirstWhere')->once()->andReturnNull();

        $this->expectException(ResourceNotFoundException::class);

        $this->handler->handle($this->givenDTO());
    }

    public function test_fee_exclusion_rejects_an_amount_above_the_net_balance(): void
    {
        $order = (new OrderDomainObject)
            ->setId(self::ORDER_ID)
            ->setCurrency('USD')
            ->setTotalGross(100)
            ->setTotalRefunded(20);
        $this->orderRepository->shouldReceive('findFirstWhere')->once()->andReturn($order);
        $this->refundProcessingFeeService->shouldReceive('forOrder')->once()->with($order)->andReturn(3.0);
        $this->refundStripeOrderHandler->shouldNotReceive('handle');
        $this->refundOfflineOrderHandler->shouldNotReceive('handle');

        $this->expectException(RefundNotPossibleException::class);
        $this->handler->handle(new RefundOrderDTO(self::EVENT_ID, self::ORDER_ID, 78, false, false, false));
    }

    public function test_fee_exclusion_allows_the_net_balance(): void
    {
        $order = (new OrderDomainObject)
            ->setId(self::ORDER_ID)
            ->setCurrency('USD')
            ->setTotalGross(100)
            ->setTotalRefunded(20)
            ->setPaymentProvider(PaymentProviders::STRIPE->name);
        $dto = new RefundOrderDTO(self::EVENT_ID, self::ORDER_ID, 77, false, false, false);
        $this->orderRepository->shouldReceive('findFirstWhere')->once()->andReturn($order);
        $this->refundProcessingFeeService->shouldReceive('forOrder')->once()->with($order)->andReturn(3.0);
        $this->refundStripeOrderHandler->shouldReceive('handle')->once()->with($dto)->andReturn($order);

        $this->assertSame($order, $this->handler->handle($dto));
    }

    public function test_fee_inclusion_allows_the_remaining_balance(): void
    {
        $this->givenOrderIsFound(PaymentProviders::STRIPE->name);
        $dto = new RefundOrderDTO(self::EVENT_ID, self::ORDER_ID, 80, false, false, true);
        $this->refundProcessingFeeService->shouldNotReceive('forOrder');
        $this->refundStripeOrderHandler->shouldReceive('handle')->once()->with($dto)->andReturn(new OrderDomainObject);

        $this->handler->handle($dto);
    }

    private function givenDTO(): RefundOrderDTO
    {
        return new RefundOrderDTO(
            event_id: self::EVENT_ID,
            order_id: self::ORDER_ID,
            amount: 50.0,
            notify_buyer: false,
            cancel_order: false,
        );
    }

    private function givenOrderIsFound(?string $paymentProvider, bool $isManuallyCreated = false): void
    {
        $order = (new OrderDomainObject)
            ->setId(self::ORDER_ID)
            ->setPaymentProvider($paymentProvider)
            ->setIsManuallyCreated($isManuallyCreated);

        $this->orderRepository->shouldReceive('findFirstWhere')
            ->once()
            ->with([
                OrderDomainObjectAbstract::EVENT_ID => self::EVENT_ID,
                OrderDomainObjectAbstract::ID => self::ORDER_ID,
            ])
            ->andReturn($order);
    }
}
