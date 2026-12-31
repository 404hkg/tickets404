<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\Services\Domain\Order\FpsHkqrPayloadGenerator;
use PHPUnit\Framework\TestCase;

class FpsHkqrPayloadGeneratorTest extends TestCase
{
    public function test_generates_hkqr_for_each_fps_proxy_type_with_valid_crc(): void
    {
        $generator = new FpsHkqrPayloadGenerator;

        foreach ([
            ['FPS_ID', '12345678', '020812345678'],
            ['PHONE', '+852-12345678', '0313+852-12345678'],
            ['EMAIL', 'buyer@example.com', '0417buyer@example.com'],
        ] as [$type, $value, $expectedProxy]) {
            $payload = $generator->generate($type, $value, '120.00', 'ORD-123', 'Payee 123');
            $withoutCrc = substr($payload, 0, -4);
            $merchantAccount = substr($payload, strpos($payload, 'hk.com.hkicl'));

            $this->assertStringContainsString('hk.com.hkicl'.$expectedProxy, $merchantAccount);
            $this->assertStringContainsString('53033445406120.00', $payload);
            $this->assertStringContainsString('62110107ORD-123', $payload);
            $this->assertSame(
                strtoupper(str_pad(dechex($generator->crc16($withoutCrc)), 4, '0', STR_PAD_LEFT)),
                substr($payload, -4),
            );
        }
    }

    public function test_crc16_ccitt_false_check_value(): void
    {
        $this->assertSame(0x29B1, (new FpsHkqrPayloadGenerator)->crc16('123456789'));
    }
}
