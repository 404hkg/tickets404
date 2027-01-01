<?php

namespace Tests\Unit\Services\Domain\Ferry;

use HiEvents\Repository\Interfaces\FerryRepositoryInterface;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use HiEvents\Services\Domain\Ferry\FerrySailingChangeNotificationService;
use HiEvents\Services\Domain\Ferry\FerryService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class FerryServiceTest extends TestCase
{
    public function test_shift_preserves_time_across_months_and_negative_offsets(): void
    {
        $service = new FerryService(
            Mockery::mock(FerryRepositoryInterface::class),
            Mockery::mock(FerrySailingChangeNotificationService::class),
            Mockery::mock(FerryWaitlistService::class),
            Mockery::mock(ProvisionalFerrySailingService::class),
        );

        $this->assertSame('2030-03-02 23:45:00', $service->shiftDate('2030-02-28 23:45:00', 2));
        $this->assertSame('2030-02-27 23:45:00', $service->shiftDate('2030-02-28 23:45:00', -1));
    }

    public function test_staff_hold_cannot_exceed_capacity(): void
    {
        $handler = new FerryHandler(Mockery::mock(FerryService::class), Mockery::mock(ProvisionalFerrySailingService::class));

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

    public function test_provisional_minimum_requires_a_deadline_and_fits_capacity_after_staff_hold(): void
    {
        $handler = new FerryHandler(Mockery::mock(FerryService::class), Mockery::mock(ProvisionalFerrySailingService::class));
        $input = [
            'direction' => 'OUTBOUND',
            'departs_at' => '2030-06-01 09:00:00',
            'departure_pier_id' => 1,
            'arrival_label' => 'Island',
            'capacity' => 20,
            'staff_hold' => 2,
            'min_passengers' => 19,
        ];

        try {
            $handler->saveSailing(1, $input);
            $this->fail('Expected missing deadline validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('confirmation_deadline_at', $exception->errors());
        }

        $input['confirmation_deadline_at'] = '2030-06-01 08:00:00';
        try {
            $handler->saveSailing(1, $input);
            $this->fail('Expected capacity validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('min_passengers', $exception->errors());
        }
    }

    public function test_zero_and_blank_minimum_are_normalized_to_no_minimum(): void
    {
        $input = [...$this->sailingInput(), 'arrives_at' => null, 'min_passengers' => null];
        $service = Mockery::mock(FerryService::class);
        $service->shouldReceive('saveSailing')->times(3)->with(1, $input, null, false, null)->andReturn([]);
        $handler = new FerryHandler($service, Mockery::mock(ProvisionalFerrySailingService::class));

        foreach ([0, '0', ''] as $minimum) {
            $handler->saveSailing(1, [...$input, 'min_passengers' => $minimum]);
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

        (new FerryService($repository, Mockery::mock(FerrySailingChangeNotificationService::class), Mockery::mock(FerryWaitlistService::class), Mockery::mock(ProvisionalFerrySailingService::class)))->deleteSailing(1, 2);
    }

    public function test_schedule_changes_register_a_notification_after_commit(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $notification = Mockery::mock(FerrySailingChangeNotificationService::class);
        $notification->shouldReceive('queueAfterCommit')->once()->withArgs(function ($eventId, $sailingId, $old, $new, $note) {
            $this->assertSame(1, $eventId);
            $this->assertSame(2, $sailingId);
            $this->assertSame('2030-06-01T10:00:00+00:00', $old['departs_at']);
            $this->assertSame('2030-06-01T11:00:00+00:00', $new['departs_at']);
            $this->assertNull($note);

            return true;
        });

        $repository = $this->sailingRepository(
            changed: ['departs_at' => '2030-06-01 11:00:00'],
        );

        (new FerryService($repository, $notification, $this->waitlistForSavedSailing(), Mockery::mock(ProvisionalFerrySailingService::class)))->saveSailing(1, $this->sailingInput(), 2, true);
    }

    public function test_direction_changes_register_a_notification_after_commit(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $notification = Mockery::mock(FerrySailingChangeNotificationService::class);
        $notification->shouldReceive('queueAfterCommit')->once()->withArgs(function ($eventId, $sailingId, $old, $new) {
            $this->assertSame('OUTBOUND', $old['direction']);
            $this->assertSame('RETURN', $new['direction']);

            return true;
        });

        (new FerryService($this->sailingRepository(
            changed: ['direction' => 'RETURN'],
        ), $notification, $this->waitlistForSavedSailing(), Mockery::mock(ProvisionalFerrySailingService::class)))->saveSailing(1, $this->sailingInput(), 2, true);
    }

    public function test_non_schedule_edits_do_not_register_notifications(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $notification = Mockery::mock(FerrySailingChangeNotificationService::class);
        $notification->shouldNotReceive('queueAfterCommit');

        (new FerryService($this->sailingRepository(['description' => 'Corrected typo']), $notification, $this->waitlistForSavedSailing(), Mockery::mock(ProvisionalFerrySailingService::class)))
            ->saveSailing(1, $this->sailingInput(), 2, true);
    }

    public function test_notify_guests_false_suppresses_schedule_notifications(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $notification = Mockery::mock(FerrySailingChangeNotificationService::class);
        $notification->shouldNotReceive('queueAfterCommit');

        (new FerryService($this->sailingRepository(['departs_at' => '2030-06-01 11:00:00']), $notification, $this->waitlistForSavedSailing(), Mockery::mock(ProvisionalFerrySailingService::class)))
            ->saveSailing(1, $this->sailingInput(), 2, false);
    }

    public function test_omitting_notify_guests_suppresses_schedule_notifications(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $notification = Mockery::mock(FerrySailingChangeNotificationService::class);
        $notification->shouldNotReceive('queueAfterCommit');

        (new FerryService($this->sailingRepository(['departs_at' => '2030-06-01 11:00:00']), $notification, $this->waitlistForSavedSailing(), Mockery::mock(ProvisionalFerrySailingService::class)))
            ->saveSailing(1, $this->sailingInput(), 2);
    }

    public function test_handler_defaults_notifications_to_false_and_preserves_explicit_opt_in(): void
    {
        $input = [...$this->sailingInput(), 'arrives_at' => null];
        $service = Mockery::mock(FerryService::class);
        $service->shouldReceive('saveSailing')->once()->with(1, $input, 2, false, null)->andReturn([]);
        $service->shouldReceive('saveSailing')->once()->with(1, $input, 2, true, null)->andReturn([]);
        $handler = new FerryHandler($service, Mockery::mock(ProvisionalFerrySailingService::class));

        $handler->saveSailing(1, $input, 2);
        $handler->saveSailing(1, [...$input, 'notify_guests' => true], 2);
    }

    public function test_handler_removes_notification_options_before_saving_sailing(): void
    {
        $service = Mockery::mock(FerryService::class);
        $service->shouldReceive('saveSailing')->once()->with(
            1,
            Mockery::on(fn ($data) => ! isset($data['notify_guests'], $data['change_note'])),
            2,
            false,
            'Schedule updated',
        )->andReturn([]);
        $input = $this->sailingInput();
        $input['arrives_at'] = null;

        (new FerryHandler($service, Mockery::mock(ProvisionalFerrySailingService::class)))->saveSailing(1, [
            ...$input,
            'notify_guests' => false,
            'change_note' => ' Schedule updated ',
        ], 2);
    }

    public function test_sailing_change_settings_are_optional_and_validate_bounds(): void
    {
        $input = [...$this->sailingInput(), 'arrives_at' => null];
        $service = Mockery::mock(FerryService::class);
        foreach ([
            [],
            ['change_cutoff_hours' => null, 'manifest_locked' => false],
            ['change_cutoff_hours' => 0, 'manifest_locked' => true],
            ['change_cutoff_hours' => 720],
        ] as $settings) {
            $service->shouldReceive('saveSailing')->once()->with(1, [...$input, ...$settings], 2, false, null)->andReturn([]);
        }
        $handler = new FerryHandler($service, Mockery::mock(ProvisionalFerrySailingService::class));
        foreach ([[], ['change_cutoff_hours' => null, 'manifest_locked' => false], ['change_cutoff_hours' => 0, 'manifest_locked' => true], ['change_cutoff_hours' => 720]] as $settings) {
            $handler->saveSailing(1, [...$input, ...$settings], 2);
        }

        foreach ([
            ['change_cutoff_hours', -1],
            ['change_cutoff_hours', 721],
            ['change_cutoff_hours', 1.5],
            ['manifest_locked', 'invalid'],
        ] as [$field, $value]) {
            try {
                $handler->saveSailing(1, [...$input, $field => $value], 2);
                $this->fail('Expected validation failure');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
    }

    public function test_event_change_cutoff_validation_and_legacy_refund_window_request(): void
    {
        $service = Mockery::mock(FerryService::class);
        foreach ([['refund_window_hours' => 72], ['ferry_change_cutoff_hours' => 0], ['ferry_change_cutoff_hours' => 720]] as $settings) {
            $service->shouldReceive('saveFerrySettings')->once()->with(1, $settings)->andReturn($settings);
        }
        $handler = new FerryHandler($service, Mockery::mock(ProvisionalFerrySailingService::class));
        foreach ([['refund_window_hours' => 72], ['ferry_change_cutoff_hours' => 0], ['ferry_change_cutoff_hours' => 720]] as $settings) {
            $this->assertSame($settings, $handler->saveRefundWindow(1, $settings));
        }

        foreach ([-1, 721, 1.5, null] as $hours) {
            try {
                $handler->saveRefundWindow(1, ['ferry_change_cutoff_hours' => $hours]);
                $this->fail('Expected validation failure');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('ferry_change_cutoff_hours', $exception->errors());
            }
        }
    }

    private function waitlistForSavedSailing(): FerryWaitlistService
    {
        $waitlist = Mockery::mock(FerryWaitlistService::class);
        $waitlist->shouldReceive('capacitySnapshot')->twice()->with(1, 2)->andReturn([
            'active_booked_seats' => 0,
            'active_waitlist_holds' => 0,
            'bookable_capacity' => 20,
            'public_available' => 20,
        ]);
        $waitlist->shouldReceive('processAvailableSeats')->once()->with(1, 2);
        $waitlist->shouldReceive('waitingCount')->once()->with(2)->andReturn(0);

        return $waitlist;
    }

    private function sailingRepository(array $changed = []): FerryRepositoryInterface
    {
        $pier = (object) [
            'id' => 3, 'name' => 'Central Pier', 'colour' => '#123456', 'symbol' => 'circle',
            'is_tbc' => false, 'short_description' => null, 'sort_order' => 0,
        ];
        $sailing = (object) [
            'id' => 2, 'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01 10:00:00',
            'arrives_at' => '2030-06-01 11:00:00', 'departure_pier_id' => 3,
            'arrival_label' => 'Island', 'boat_name' => 'Ferry', 'capacity' => 20,
            'staff_hold' => 0, 'description' => 'Description', 'price' => 0,
            'is_hidden' => false, 'sort_order' => 0,
        ];
        $updated = (object) [...(array) $sailing, ...$changed];

        $repository = Mockery::mock(FerryRepositoryInterface::class);
        $repository->shouldReceive('timezone')->once()->with(1)->andReturn('UTC');
        $repository->shouldReceive('lockEvent')->once()->with(1);
        $repository->shouldReceive('pier')->once()->with(1, 3, true)->andReturn($pier);
        $repository->shouldReceive('sailing')->once()->with(1, 2, true)->andReturn($sailing);
        $repository->shouldReceive('piersIncludingDeleted')->twice()->with(1)->andReturn(collect([$pier]));
        $repository->shouldReceive('updateSailing')->once()->with(1, 2, $this->sailingInput())->andReturn($updated);
        $repository->shouldReceive('bookingCounts')->once()->with(1)->andReturn(collect());

        return $repository;
    }

    private function sailingInput(): array
    {
        return [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01 10:00:00',
            'arrives_at' => '2030-06-01 11:00:00', 'departure_pier_id' => 3,
            'arrival_label' => 'Island', 'boat_name' => 'Ferry', 'capacity' => 20,
            'staff_hold' => 0, 'description' => 'Description', 'price' => 0,
            'is_hidden' => false, 'sort_order' => 0,
        ];
    }
}
