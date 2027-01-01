<?php

namespace HiEvents\Services\Domain\Order;

use HiEvents\DomainObjects\Enums\PaymentMethodFeeScope;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Enums\TaxCalculationType;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\Helper\Currency;
use HiEvents\Repository\Interfaces\OrderItemRepositoryInterface;

class OrderPaymentMethodPricingService
{
    public function __construct(
        private readonly OrderItemRepositoryInterface $orderItemRepository,
        private readonly OrderManagementService $orderManagementService,
        private readonly OrderPlatformFeePassThroughService $platformFeeService,
    ) {}

    public function reprice(OrderDomainObject $order, PaymentProviders $paymentProvider): bool
    {
        $updatedItems = collect();
        $pricingChanged = false;

        foreach ($order->getOrderItems() ?? [] as $item) {
            $snapshot = $item->getFeePricingSnapshot();

            if (! is_array($snapshot)) {
                $updatedItems->push($item);

                continue;
            }

            $pricing = $this->calculateItemPricing($item, $snapshot, $paymentProvider);
            $itemPricingChanged = $this->hasChanged($item, $pricing);
            $pricingChanged = $pricingChanged || $itemPricingChanged;

            if ($itemPricingChanged) {
                $item = $this->orderItemRepository->updateFromArray($item->getId(), $pricing);
            }

            $updatedItems->push($item);
        }

        if (! $pricingChanged) {
            return false;
        }

        $this->orderManagementService->updateOrderTotals($order, $updatedItems);

        return true;
    }

    private function calculateItemPricing(
        OrderItemDomainObject $item,
        array $snapshot,
        PaymentProviders $paymentProvider,
    ): array {
        $quantity = $item->getQuantity();
        $price = $item->getPrice();
        $feesPerUnit = 0.0;
        $fees = [];
        $taxes = [];

        foreach ($snapshot['fees'] ?? [] as $rule) {
            $scope = PaymentMethodFeeScope::tryFrom($rule['payment_method_scope'] ?? PaymentMethodFeeScope::ALL->value)
                ?? PaymentMethodFeeScope::ALL;

            if (! $scope->appliesTo($paymentProvider)) {
                continue;
            }

            $amountPerUnit = $price === 0.0 ? 0.0 : $this->calculateRuleAmount($rule, $price);
            $feesPerUnit += $amountPerUnit;
            $fees[] = [
                'name' => $rule['name'],
                'rate' => $rule['rate'],
                'type' => $rule['type'],
                'value' => $amountPerUnit * $quantity,
            ];
        }

        $taxBase = $price + $feesPerUnit;
        $taxTotal = 0.0;
        foreach ($snapshot['taxes'] ?? [] as $rule) {
            $amountPerUnit = $taxBase === 0.0 ? 0.0 : $this->calculateRuleAmount($rule, $taxBase);
            $taxTotal += $amountPerUnit * $quantity;
            $taxes[] = [
                'name' => $rule['name'],
                'rate' => $rule['rate'],
                'type' => $rule['type'],
                'value' => $amountPerUnit * $quantity,
            ];
        }

        $platformFee = $this->platformFeeService->calculatePlatformFeeFromSnapshot(
            $snapshot['platform_fee'] ?? null,
            ($price * $quantity) + ($feesPerUnit * $quantity) + $taxTotal,
            $quantity,
        );

        if ($platformFee > 0) {
            $fees[] = [
                'name' => OrderPlatformFeePassThroughService::getPlatformFeeName(),
                'rate' => $platformFee,
                'type' => TaxCalculationType::FIXED->name,
                'value' => $platformFee,
            ];
        }

        $feeTotal = ($feesPerUnit * $quantity) + $platformFee;
        $totalBeforeAdditions = Currency::round($price * $quantity);

        return [
            'total_before_additions' => $totalBeforeAdditions,
            'total_tax' => $taxTotal,
            'total_service_fee' => $feeTotal,
            'total_gross' => Currency::round($totalBeforeAdditions + $taxTotal + $feeTotal),
            'taxes_and_fees_rollup' => array_filter([
                'fees' => $fees,
                'taxes' => $taxes,
            ]),
        ];
    }

    private function calculateRuleAmount(array $rule, float $price): float
    {
        return match ($rule['type']) {
            TaxCalculationType::FIXED->name => (float) $rule['rate'],
            TaxCalculationType::PERCENTAGE->name => ($price * (float) $rule['rate']) / 100,
            default => 0.0,
        };
    }

    private function hasChanged(OrderItemDomainObject $item, array $pricing): bool
    {
        foreach (['total_before_additions', 'total_tax', 'total_service_fee', 'total_gross'] as $field) {
            $getter = 'get'.str_replace(' ', '', ucwords(str_replace('_', ' ', $field)));
            if (abs((float) $item->$getter() - Currency::round((float) $pricing[$field])) > 0.00001) {
                return true;
            }
        }

        return $item->getTaxesAndFeesRollup() != $pricing['taxes_and_fees_rollup'];
    }
}
