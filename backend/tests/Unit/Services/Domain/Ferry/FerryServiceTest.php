<?php

namespace Tests\Unit\Services\Domain\Ferry;

use HiEvents\Repository\Interfaces\FerryRepositoryInterface;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use HiEvents\Services\Domain\Ferry\FerryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class FerryServiceTest extends TestCase
{
    public function test_shift_preserves_time_across_months_and_negative_offsets(): void
    {
        $service = new FerryService(Mockery::mock(FerryRepositoryInterface::class));

        $this->assertSame('2030-03-02 23:45:00', $service->shiftDate('2030-02-28 23:45:00', 2));
        $this->assertSame('2030-02-27 23:45:00', $service->shiftDate('2030-02-28 23:45:00', -1));
    }

    public function test_staff_hold_cannot_exceed_capacity(): void
    {
        $handler = new FerryHandler(Mockery::mock(FerryService::class));

        try {
            $handler->saveSailing(1, [
                'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01 09:00:00',
                'departure_pier_id' => 1, 'arrival_label' => 'Island', 'capacity' => 20, 'staff_hold' => 21,
            ]);
            $this->fail('Expected validation failure');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('staff_hold', $exception->errors());
        }
    }

    public function test_sailing_with_active_bookings_cannot_be_deleted(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $repository = Mockery::mock(FerryRepositoryInterface::class);
        $repository->shouldReceive('lockEvent')->once()->with(1);
        $repository->shouldReceive('sailing')->once()->with(1, 2, true)->andReturn((object) ['id' => 2]);
        $repository->shouldReceive('sailingHasActiveBookings')->once()->with(1, 2)->andReturnTrue();
        $repository->shouldNotReceive('deleteSailing');

        $this->expectException(ValidationException::class);

        (new FerryService($repository))->deleteSailing(1, 2);
    }
}
