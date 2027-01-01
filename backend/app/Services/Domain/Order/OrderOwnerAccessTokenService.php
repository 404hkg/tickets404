<?php

namespace HiEvents\Services\Domain\Order;

use HiEvents\DomainObjects\OrderDomainObject;
use Illuminate\Config\Repository;

class OrderOwnerAccessTokenService
{
    private const VALIDITY_DAYS = 30;

    public function __construct(private readonly Repository $config) {}

    public function tokenFor(OrderDomainObject $order): string
    {
        $expiresAt = now()->addDays(self::VALIDITY_DAYS)->timestamp;

        return $expiresAt.'.'.$this->signature($order, $expiresAt);
    }

    public function isValid(OrderDomainObject $order, ?string $token): bool
    {
        if ($token === null || ! preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $token, $matches)) {
            return false;
        }

        $expiresAt = (int) $matches[1];

        return $expiresAt >= now()->timestamp
            && $expiresAt <= now()->addDays(self::VALIDITY_DAYS)->timestamp
            && hash_equals($this->signature($order, $expiresAt), $matches[2]);
    }

    private function signature(OrderDomainObject $order, int $expiresAt): string
    {
        return hash_hmac('sha256', implode('|', [
            'order-owner-access',
            $order->getEventId(),
            $order->getId(),
            $order->getShortId(),
            $expiresAt,
        ]), (string) $this->config->get('app.key'));
    }
}
