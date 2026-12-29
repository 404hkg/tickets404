<?php

namespace HiEvents\Services\Domain\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Helper\Currency;
use HiEvents\Repository\Interfaces\OrderPaymentPlatformFeeRepositoryInterface;

class RefundProcessingFeeService
{
    public function __construct(
        private readonly OrderPaymentPlatformFeeRepositoryInterface $fees,
    ) {}

    public function forOrder(OrderDomainObject $order): float
    {
        $fee = $this->fees->findFirstWhere([
            'order_id' => $order->getId(),
            'payment_platform' => PaymentProviders::STRIPE->value,
        ]);

        if ($fee !== null && strcasecmp($fee->getCurrency(), $order->getCurrency()) === 0) {
            $rollup = $fee->getFeeRollup();
            if (is_string($rollup)) {
                $rollup = json_decode($rollup, true);
            }

            if (is_array($rollup) && isset($rollup['total_fee']) && is_numeric($rollup['total_fee'])) {
                return max(0, Currency::fromMinorUnits((int) $rollup['total_fee'], $order->getCurrency()));
            }
        }

        return max(0, $order->getTotalFee());
    }
}
