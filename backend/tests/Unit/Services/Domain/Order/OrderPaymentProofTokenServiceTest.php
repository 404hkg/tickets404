<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use Tests\TestCase;

class OrderPaymentProofTokenServiceTest extends TestCase
{
    public function test_token_is_order_scoped_and_validates_with_constant_time_comparison(): void
    {
        $service = new OrderPaymentProofTokenService(config());
        $order = (new OrderDomainObject)
            ->setId(8)
            ->setEventId(10)
            ->setShortId('order-short')
            ->setPaymentProofTokenCreatedAt('2026-01-01 12:00:00');
        $token = $service->tokenFor($order);

        $this->assertNotNull($token);
        $this->assertTrue($service->isValid($order, $token));
        $this->assertFalse($service->isValid($order, str_repeat('0', 64)));
        $this->assertFalse($service->isValid((new OrderDomainObject)
            ->setId(9)
            ->setEventId(10)
            ->setShortId('order-short')
            ->setPaymentProofTokenCreatedAt('2026-01-01 12:00:00'), $token));
    }

    public function test_orders_without_a_token_creation_timestamp_have_no_upload_token(): void
    {
        $service = new OrderPaymentProofTokenService(config());

        $this->assertNull($service->tokenFor(new OrderDomainObject));
        $this->assertFalse($service->isValid(new OrderDomainObject, str_repeat('a', 64)));
    }
}
