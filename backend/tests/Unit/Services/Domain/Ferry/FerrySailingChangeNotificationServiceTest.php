<?php

namespace Tests\Unit\Services\Domain\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerrySailingChangeNotificationService;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FerrySailingChangeNotificationServiceTest extends TestCase
{
    public static function groupCases(): array
    {
        return [
            'edit same name' => [false, 'same-name'],
            'move same name' => [true, 'same-name'],
            'edit different names' => [false, 'same-email'],
            'move different names' => [true, 'same-email'],
            'edit different emails' => [false, 'different-email'],
            'move different emails' => [true, 'different-email'],
            'edit buyer also affected' => [false, 'buyer-affected'],
            'move buyer only' => [true, 'buyer-affected'],
        ];
    }

    #[DataProvider('groupCases')]
    public function test_group_notifications_are_private_and_deduplicated(bool $move, string $type): void
    {
        Mail::fake();
        $buyer = 'buyer@example.com';
        $sameEmail = in_array($type, ['same-name', 'same-email'], true);
        $firstEmail = $type === 'buyer-affected' ? ' BUYER@example.com ' : ($sameEmail ? $buyer : 'alice@example.com');
        $secondEmail = $sameEmail ? ' BUYER@EXAMPLE.COM ' : 'bob@example.com';
        $guests = collect([
            (object) ['id' => 4, 'order_id' => 20, 'first_name' => ' Alice ', 'last_name' => ' Smith ', 'email' => $firstEmail, 'order_email' => $buyer, 'locale' => 'en'],
            (object) ['id' => 5, 'order_id' => 20, 'first_name' => $type === 'same-name' ? 'alice' : 'Bob', 'last_name' => 'smith', 'email' => $secondEmail, 'order_email' => $buyer, 'locale' => 'en'],
        ]);
        $affected = $move ? $guests->take(1) : $guests;
        $bookings = Mockery::mock(FerryBookingRepository::class);
        $bookings->shouldReceive('notificationRecipients')->once()->with(...($move ? [10, 5] : [10, null, 8]))->andReturn($affected);
        $bookings->shouldReceive('notificationOrderAttendees')->once()->with(10, [20])->andReturn($guests);
        $outbound = ['direction' => 'OUTBOUND', 'sailing_id' => 8, 'departure_pier' => ['name' => 'Central', 'is_tbc' => false], 'departs_at' => '2030-06-01T10:00:00+00:00', 'arrives_at' => null, 'arrival_label' => null, 'boat_name' => null];
        $return = array_replace($outbound, ['direction' => 'RETURN', 'sailing_id' => 9, 'departure_pier' => ['name' => 'Island', 'is_tbc' => false]]);
        $details = Mockery::mock(FerryTicketDetailsService::class);
        $details->shouldReceive('forAttendees')->once()->with(10, [4, 5])->andReturn([4 => [$outbound, $return], 5 => [$outbound, $return]]);
        $details->shouldReceive('communityRuleReminders')->once()->with(10)->andReturn([['short_reminder' => 'Be kind']]);
        $event = (new EventDomainObject)->setId(10)->setTitle('Island Event')->setTimezone('UTC');
        $events = Mockery::mock(EventRepositoryInterface::class);
        $events->shouldReceive('loadRelation')->once()->andReturnSelf();
        $events->shouldReceive('findById')->once()->with(10)->andReturn($event);
        DB::shouldReceive('afterCommit')->once()->andReturnUsing(fn ($callback) => $callback());
        $service = new FerrySailingChangeNotificationService($bookings, $events, $details);
        if ($move) {
            $service->queueMovedGuestAfterCommit(10, 5, $outbound, $outbound);
        } else {
            $service->queueAfterCommit(10, 8, $outbound, $outbound, null);
        }

        Mail::assertQueued(FerrySailingChangedMail::class, $sameEmail || ($move && $type === 'buyer-affected') ? 1 : ($move ? 2 : ($type === 'buyer-affected' ? 2 : 3)));
        Mail::assertQueued(FerrySailingChangedMail::class, function ($mail) use ($type) {
            if (! $mail->hasTo('buyer@example.com') && ! $mail->hasTo('BUYER@example.com')) {
                return false;
            }
            $html = $mail->render();

            return $mail->content()->with['sailings'] === []
                && ! str_contains($html, 'Ferry sailings')
                && str_contains($html, 'Group ferry recap')
                && str_contains($html, 'Outbound ferry')
                && str_contains($html, 'Return ferry')
                && str_contains($html, '2 guests')
                && ($type === 'same-name'
                    ? ! str_contains($html, 'Alice Smith')
                    : str_contains($html, 'Alice Smith') && str_contains($html, 'Bob smith'));
        });
        if (! $sameEmail && ! ($move && $type === 'buyer-affected')) {
            $personal = $type === 'buyer-affected' ? 'bob@example.com' : 'alice@example.com';
            Mail::assertQueued(FerrySailingChangedMail::class, function ($mail) use ($personal) {
                $html = $mail->render();

                return $mail->hasTo($personal)
                    && ! str_contains($html, 'Group ferry recap')
                    && str_contains($html, 'Ferry sailings')
                    && ! str_contains($html, 'Alice Smith')
                    && ! str_contains($html, 'Bob smith')
                    && str_contains($html, 'Outbound ferry')
                    && str_contains($html, 'Return ferry')
                    && str_contains($html, 'Be kind');
            });
        }
    }

    public function test_recap_does_not_hide_personal_sailings_from_another_order(): void
    {
        Mail::fake();
        $guests = collect([
            (object) ['id' => 4, 'order_id' => 20, 'first_name' => 'Alice', 'last_name' => 'Smith', 'email' => 'buyer@example.com', 'order_email' => 'buyer@example.com', 'locale' => 'en'],
            (object) ['id' => 5, 'order_id' => 20, 'first_name' => 'Bob', 'last_name' => 'Smith', 'email' => 'buyer@example.com', 'order_email' => 'buyer@example.com', 'locale' => 'en'],
            (object) ['id' => 6, 'order_id' => 21, 'first_name' => 'Alice', 'last_name' => 'Smith', 'email' => 'buyer@example.com', 'order_email' => 'buyer@example.com', 'locale' => 'en'],
        ]);
        $outbound = ['direction' => 'OUTBOUND', 'sailing_id' => 8, 'departure_pier' => ['name' => 'Central', 'is_tbc' => false], 'departs_at' => '2030-06-01T10:00:00+00:00', 'arrives_at' => null, 'arrival_label' => null, 'boat_name' => null];
        $personal = array_replace($outbound, ['sailing_id' => 9, 'departure_pier' => ['name' => 'Other Pier', 'is_tbc' => false]]);
        $bookings = Mockery::mock(FerryBookingRepository::class);
        $bookings->shouldReceive('notificationRecipients')->once()->with(10, null, 8)->andReturn($guests->only([0, 2]));
        $bookings->shouldReceive('notificationOrderAttendees')->once()->with(10, [20, 21])->andReturn($guests);
        $details = Mockery::mock(FerryTicketDetailsService::class);
        $details->shouldReceive('forAttendees')->once()->with(10, [4, 5, 6])->andReturn([4 => [$outbound], 5 => [$outbound], 6 => [$personal]]);
        $details->shouldReceive('communityRuleReminders')->once()->with(10)->andReturn([]);
        $event = (new EventDomainObject)->setId(10)->setTitle('Island Event')->setTimezone('UTC');
        $events = Mockery::mock(EventRepositoryInterface::class);
        $events->shouldReceive('loadRelation')->once()->andReturnSelf();
        $events->shouldReceive('findById')->once()->with(10)->andReturn($event);
        DB::shouldReceive('afterCommit')->once()->andReturnUsing(fn ($callback) => $callback());

        (new FerrySailingChangeNotificationService($bookings, $events, $details))
            ->queueAfterCommit(10, 8, $outbound, $outbound, null);

        Mail::assertQueued(FerrySailingChangedMail::class, 1);
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->content()->with['sailings'] === [$personal]
            && str_contains($mail->render(), 'Ferry sailings')
            && str_contains($mail->render(), 'Other Pier')
            && str_contains($mail->render(), 'Group ferry recap'));
    }

    public function test_moved_guest_mail_is_queued_only_after_commit(): void
    {
        Mail::fake();
        $recipient = (object) ['id' => 4, 'order_id' => 20, 'email' => 'guest@example.com', 'order_email' => 'buyer@example.com', 'locale' => 'en'];
        $bookingRepository = Mockery::mock(FerryBookingRepository::class);
        $bookingRepository->shouldReceive('notificationRecipients')->once()->with(10, 5)->andReturn(collect([$recipient]));
        $bookingRepository->shouldReceive('notificationOrderAttendees')->once()->with(10, [20])->andReturn(collect([$recipient]));
        $details = Mockery::mock(FerryTicketDetailsService::class);
        $details->shouldReceive('forAttendees')->once()->with(10, [4])->andReturn([4 => [['direction' => 'OUTBOUND']]]);
        $details->shouldReceive('communityRuleReminders')->once()->with(10)->andReturn([]);
        $event = (new EventDomainObject)->setId(10)->setTitle('Island Event')->setTimezone('UTC');
        $eventRepository = Mockery::mock(EventRepositoryInterface::class);
        $eventRepository->shouldReceive('loadRelation')->once()->with(Mockery::type(Relationship::class))->andReturnSelf();
        $eventRepository->shouldReceive('findById')->once()->with(10)->andReturn($event);
        $callback = null;
        DB::shouldReceive('afterCommit')->once()->andReturnUsing(function ($registered) use (&$callback) {
            $callback = $registered;
        });

        (new FerrySailingChangeNotificationService($bookingRepository, $eventRepository, $details))
            ->queueMovedGuestAfterCommit(10, 5, ['id' => 1], ['id' => 2]);
        Mail::assertNothingOutgoing();
        $callback();
        Mail::assertQueued(FerrySailingChangedMail::class, 1);
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->hasTo('guest@example.com')
            && $mail->content()->with['newSailing']['id'] === 2);
    }

    public function test_change_mail_omits_blank_locations_for_both_directions(): void
    {
        $event = (new EventDomainObject)->setId(10)->setTitle('Island Event')->setTimezone('UTC');
        $sailing = [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01T10:00:00+00:00',
            'arrives_at' => null, 'departure_pier' => ['name' => 'Central', 'is_tbc' => false],
            'arrival_label' => null, 'boat_name' => null,
        ];
        $return = array_replace($sailing, ['direction' => 'RETURN', 'arrival_label' => '']);
        $html = (new FerrySailingChangedMail($event, null, $sailing, $return))->render();

        $this->assertStringContainsString('Departure pier', $html);
        $this->assertStringContainsString('Arrival pier', $html);
        $this->assertStringNotContainsString('Arriving at', $html);
        $this->assertStringNotContainsString('Departing from', $html);
    }

    public function test_it_queues_mail_for_distinct_recipients_after_commit(): void
    {
        Mail::fake();
        $recipients = collect([
            (object) ['id' => 4, 'order_id' => 20, 'email' => 'one@example.com', 'locale' => 'en'],
            (object) ['id' => 5, 'order_id' => 21, 'email' => 'ONE@example.com', 'locale' => 'fr'],
            (object) ['id' => 6, 'order_id' => 22, 'email' => '  ', 'order_email' => 'two@example.com', 'locale' => 'fr'],
        ]);
        $bookingRepository = Mockery::mock(FerryBookingRepository::class);
        $bookingRepository->shouldReceive('notificationRecipients')->once()->with(10, null, 8)->andReturn($recipients);
        $bookingRepository->shouldReceive('notificationOrderAttendees')->once()->with(10, [20, 21, 22])->andReturn($recipients);
        $details = Mockery::mock(FerryTicketDetailsService::class);
        $details->shouldReceive('forAttendees')->once()->with(10, [4, 5, 6])->andReturn([]);
        $details->shouldReceive('communityRuleReminders')->once()->with(10)->andReturn([]);

        $event = (new EventDomainObject)->setId(10)->setTitle('Island Event')->setTimezone('Europe/London')
            ->setEventSettings((new EventSettingDomainObject)->setSupportEmail('help@example.com'));
        $eventRepository = Mockery::mock(EventRepositoryInterface::class);
        $eventRepository->shouldReceive('loadRelation')->once()->with(Mockery::type(Relationship::class))->andReturnSelf();
        $eventRepository->shouldReceive('findById')->once()->with(10)->andReturn($event);
        DB::shouldReceive('afterCommit')->once()->andReturnUsing(fn ($callback) => $callback());

        $old = [
            'direction' => 'OUTBOUND',
            'departs_at' => '2030-06-01T10:00:00+01:00',
            'arrives_at' => '2030-06-01T11:00:00+01:00',
            'departure_pier' => ['name' => 'Old Pier', 'is_tbc' => false],
            'arrival_label' => 'Old arrival',
            'boat_name' => 'Old boat',
        ];
        $new = [
            'direction' => 'RETURN',
            'departs_at' => '2030-06-01T11:00:00+01:00',
            'arrives_at' => '2030-06-01T12:00:00+01:00',
            'departure_pier' => ['name' => 'New Pier', 'is_tbc' => false],
            'arrival_label' => 'New arrival',
            'boat_name' => 'New boat',
        ];
        (new FerrySailingChangeNotificationService($bookingRepository, $eventRepository, $details))
            ->queueAfterCommit(10, 8, $old, $new, 'Updated timetable');

        Mail::assertQueued(FerrySailingChangedMail::class, 2);
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->hasTo('two@example.com'));
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->content()->with['oldSailing'] === $old
            && $mail->content()->with['newSailing'] === $new
            && $mail->content()->with['changeNote'] === 'Updated timetable'
            && str_contains($mail->render(), 'Old Pier')
            && str_contains($mail->render(), 'New Pier')
            && str_contains($mail->render(), 'Old arrival')
            && str_contains($mail->render(), 'New arrival')
            && str_contains($mail->render(), 'Departure pier')
            && str_contains($mail->render(), 'Arrival pier')
            && str_contains($mail->render(), 'Arriving at')
            && str_contains($mail->render(), 'Departing from')
            && str_contains($mail->render(), 'Old boat')
            && str_contains($mail->render(), 'New boat')
            && str_contains($mail->render(), 'Updated timetable'));
    }
}
