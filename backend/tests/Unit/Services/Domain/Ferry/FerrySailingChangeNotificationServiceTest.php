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
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class FerrySailingChangeNotificationServiceTest extends TestCase
{
    public function test_moved_guest_mail_is_queued_only_after_commit(): void
    {
        Mail::fake();
        $recipient = (object) ['id' => 4, 'email' => 'guest@example.com', 'order_email' => 'buyer@example.com', 'locale' => 'en'];
        $bookingRepository = Mockery::mock(FerryBookingRepository::class);
        $bookingRepository->shouldReceive('notificationRecipient')->once()->with(10, 5)->andReturn($recipient);
        $details = Mockery::mock(FerryTicketDetailsService::class);
        $details->shouldReceive('forAttendee')->once()->with(10, 4)->andReturn([['direction' => 'OUTBOUND']]);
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
            (object) ['id' => 4, 'email' => 'one@example.com', 'locale' => 'en'],
            (object) ['id' => 5, 'email' => 'ONE@example.com', 'locale' => 'fr'],
            (object) ['id' => 6, 'email' => 'two@example.com', 'locale' => 'fr'],
        ]);
        $query = Mockery::mock(Builder::class);
        $query->shouldReceive('join')->once()->with('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')->andReturnSelf();
        $query->shouldReceive('where')->once()->with('attendee_ferry_bookings.ferry_sailing_id', 8)->andReturnSelf();
        $query->shouldReceive('whereNotNull')->once()->with('attendees.email')->andReturnSelf();
        $query->shouldReceive('orderBy')->once()->with('attendees.id')->andReturnSelf();
        $query->shouldReceive('get')->once()->with(['attendees.email', 'attendees.locale'])->andReturn($recipients);

        $bookingRepository = Mockery::mock(FerryBookingRepository::class);
        $bookingRepository->shouldReceive('activeBookings')->once()->with(10)->andReturn($query);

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
        (new FerrySailingChangeNotificationService($bookingRepository, $eventRepository, Mockery::mock(FerryTicketDetailsService::class)))
            ->queueAfterCommit(10, 8, $old, $new, 'Updated timetable');

        Mail::assertQueued(FerrySailingChangedMail::class, 2);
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
