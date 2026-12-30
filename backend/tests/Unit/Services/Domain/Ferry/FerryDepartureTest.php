<?php

namespace Tests\Unit\Services\Domain\Ferry;

use Carbon\Carbon;
use HiEvents\Services\Domain\Ferry\FerryDeparture;
use Tests\TestCase;

class FerryDepartureTest extends TestCase
{
    public function test_departure_is_compared_in_the_event_timezone_at_the_exact_boundary(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-08 06:59:00', 'UTC'));
        try {
            $sailing = (object) ['departs_at' => '2026-03-08 03:00:00'];
            $this->assertFalse(FerryDeparture::hasDeparted($sailing, 'America/New_York'));

            Carbon::setTestNow(Carbon::parse('2026-03-08 07:00:00', 'UTC'));
            $this->assertTrue(FerryDeparture::hasDeparted($sailing, 'America/New_York'));
        } finally {
            Carbon::setTestNow();
        }
    }
}
