<?php

namespace Tests\Unit\Resources\Attendee;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\Resources\Attendee\AttendeeResource;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Mockery;
use Tests\TestCase;

class AttendeeResourceCollectionTest extends TestCase
{
    public function test_it_batches_ferry_bookings_and_community_reminders_for_attendees(): void
    {
        $ferryBookings = [
            1 => [['direction' => 'OUTBOUND', 'arrival_label' => 'Island']],
            2 => [],
        ];
        $reminders = [['id' => 3, 'title' => 'Respect', 'short_reminder' => 'Be kind']];
        $service = Mockery::mock(FerryTicketDetailsService::class);
        $service->shouldReceive('forAttendees')->once()->with(10, [1, 2])->andReturn($ferryBookings);
        $service->shouldReceive('communityRuleReminders')->once()->with(10)->andReturn($reminders);
        $this->app->instance(FerryTicketDetailsService::class, $service);

        $attendees = AttendeeResource::collection(collect([
            $this->attendee(1),
            $this->attendee(2),
        ]))->resolve(request());

        $this->assertSame($ferryBookings[1], $attendees[0]['ferry_bookings']);
        $this->assertSame([], $attendees[1]['ferry_bookings']);
        $this->assertSame($reminders, $attendees[0]['community_rule_reminders']);
        $this->assertSame($reminders, $attendees[1]['community_rule_reminders']);
        $this->assertArrayNotHasKey('price', $attendees[0]['ferry_bookings'][0]);
    }

    private function attendee(int $id): AttendeeDomainObject
    {
        return (new AttendeeDomainObject)
            ->setId($id)
            ->setOrderId(1)
            ->setProductId(1)
            ->setProductPriceId(1)
            ->setEventId(10)
            ->setEmail('guest@example.com')
            ->setStatus('ACTIVE')
            ->setFirstName('Guest')
            ->setLastName('Example')
            ->setPublicId('public-'.$id)
            ->setShortId('attendee-'.$id)
            ->setCreatedAt('2030-01-01 10:00:00')
            ->setUpdatedAt('2030-01-01 10:00:00');
    }
}
