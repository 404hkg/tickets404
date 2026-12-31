<?php

namespace HiEvents\Services\Domain\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\OrderDomainObject;
use Illuminate\Config\Repository;

class OrderPaymentProofTokenService
{
    public function __construct(private readonly Repository $config) {}

    public function tokenFor(OrderDomainObject $order): ?string
    {
        $createdAt = $order->getPaymentProofTokenCreatedAt();
        if ($createdAt === null) {
            return null;
        }

        return hash_hmac('sha256', implode('|', [
            'offline-payment-proof',
            $order->getEventId(),
            $order->getId(),
            $order->getShortId(),
            Carbon::parse($createdAt, 'UTC')->getTimestamp(),
        ]), (string) $this->config->get('app.key'));
    }

    public function isValid(OrderDomainObject $order, ?string $token): bool
    {
        $expected = $this->tokenFor($order);

        return $expected !== null && $token !== null && hash_equals($expected, $token);
    }
}
