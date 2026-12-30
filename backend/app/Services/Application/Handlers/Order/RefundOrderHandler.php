<?php

namespace HiEvents\Services\Application\Handlers\Order;

use Brick\Money\Money;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Order\DTO\RefundOrderDTO;
use HiEvents\Services\Application\Handlers\Order\Payment\Offline\RefundOfflineOrderHandler;
use HiEvents\Services\Application\Handlers\Order\Payment\Stripe\RefundOrderHandler as RefundStripeOrderHandler;
use HiEvents\Services\Domain\Order\RefundProcessingFeeService;
use HiEvents\Values\MoneyValue;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

class RefundOrderHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RefundStripeOrderHandler $refundStripeOrderHandler,
        private readonly RefundOfflineOrderHandler $refundOfflineOrderHandler,
        private readonly DatabaseManager $database,
        private readonly OrderRefundRequestRepository $requests,
        private readonly RefundProcessingFeeService $refundProcessingFeeService,
    ) {}

    /**
     * @throws RefundNotPossibleException
     * @throws Throwable
     */
    public function handle(RefundOrderDTO $refundOrderDTO): OrderDomainObject
    {
        return $this->database->transaction(fn () => $this->refund($refundOrderDTO));
    }

    private function refund(RefundOrderDTO $refundOrderDTO): OrderDomainObject
    {
        $row = $this->requests->lockOrder($refundOrderDTO->event_id, $refundOrderDTO->order_id);
        if ($row === null) {
            throw new ResourceNotFoundException(__('Order not found'));
        }
        if ($this->requests->hasPending($refundOrderDTO->order_id)) {
            throw new RefundNotPossibleException(__('There is already a refund pending for this order.'));
        }
        if (MoneyValue::fromFloat($refundOrderDTO->amount, $row->currency)->getMoney()->isGreaterThanOrEqualTo(
            Money::of((string) $row->total_gross, $row->currency)->minus(Money::of((string) $row->total_refunded, $row->currency))
        )) {
            $this->requests->clearFerryValidity($refundOrderDTO->order_id);
        }

        $order = $this->orderRepository->findFirstWhere([
            OrderDomainObjectAbstract::EVENT_ID => $refundOrderDTO->event_id,
            OrderDomainObjectAbstract::ID => $refundOrderDTO->order_id,
        ]);

        if (! $order) {
            throw new ResourceNotFoundException(__('Order :id not found for event :eventId', [
                'id' => $refundOrderDTO->order_id,
                'eventId' => $refundOrderDTO->event_id,
            ]));
        }

        if ($refundOrderDTO->include_processing_fee === false) {
            $available = max(0, $order->getTotalGross() - $order->getTotalRefunded() - $this->refundProcessingFeeService->forOrder($order));
            if (MoneyValue::fromFloat($refundOrderDTO->amount, $order->getCurrency())->toMinorUnit()
                > MoneyValue::fromFloat($available, $order->getCurrency())->toMinorUnit()) {
                throw new RefundNotPossibleException(__('The refund amount cannot exceed the amount available to refund.'));
            }
        }

        if ($order->isPaidOutsidePlatform()) {
            return $this->refundOfflineOrderHandler->handle($refundOrderDTO);
        }

        return $this->refundStripeOrderHandler->handle($refundOrderDTO);
    }
}
