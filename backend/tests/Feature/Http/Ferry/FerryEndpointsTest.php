<?php

namespace Tests\Feature\Http\Ferry;

use Carbon\Carbon;
use HiEvents\DomainObjects\Enums\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsAccountUsers;
use Tests\TestCase;

class FerryEndpointsTest extends TestCase
{
    use ActsAsAccountUsers;
    use DatabaseTransactions;

    public function test_sailing_location_is_optional_and_can_be_cleared(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $event = $this->createEvent($accountId, $organizer);
        $headers = $this->headersFor($owner, $accountId);
        $pier = $this->postJson("/events/$event/ferry/piers", [
            'name' => 'Pier', 'colour' => '#123456', 'symbol' => 'circle',
        ], $headers)->assertCreated()->json('data.id');
        $data = [
            'direction' => 'RETURN', 'departs_at' => '2030-06-01T10:00:00+00:00',
            'departure_pier_id' => $pier, 'capacity' => 20, 'staff_hold' => 0,
        ];
        $id = $this->postJson("/events/$event/ferry/sailings", $data, $headers)
            ->assertCreated()->assertJsonPath('data.arrival_label', null)->json('data.id');
        $this->putJson("/events/$event/ferry/sailings/$id", $data + ['arrival_label' => 'Island'], $headers)
            ->assertOk()->assertJsonPath('data.arrival_label', 'Island');
        $this->putJson("/events/$event/ferry/sailings/$id", $data + ['arrival_label' => '  '], $headers)
            ->assertOk()->assertJsonPath('data.arrival_label', null);
        $this->putJson("/events/$event/ferry/sailings/$id", $data + ['arrival_label' => null], $headers)
            ->assertOk()->assertJsonPath('data.arrival_label', null);
        $this->assertDatabaseHas('event_ferry_sailings', ['id' => $id, 'arrival_label' => null]);
    }

    public function test_crud_grouping_validation_and_copy(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $source = $this->createEvent($accountId, $organizer, 'Source');
        $target = $this->createEvent($accountId, $organizer, 'Target');
        $headers = $this->headersFor($owner, $accountId);
        $pier = $this->postJson("/events/$source/ferry/piers", [
            'name' => 'Central', 'colour' => '#123456', 'symbol' => 'circle', 'is_tbc' => true,
        ], $headers)->assertCreated()->json('data.id');
        $sailing = [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01T10:00:00+00:00',
            'departure_pier_id' => $pier, 'arrival_label' => 'Island', 'capacity' => 20, 'staff_hold' => 3,
        ];
        $this->postJson("/events/$target/ferry/sailings", $sailing, $headers)->assertUnprocessable();
        $sailingId = $this->postJson("/events/$source/ferry/sailings", $sailing, $headers)
            ->assertCreated()->assertJsonPath('data.seats_available', 17)->json('data.id');
        $this->getJson("/events/$target/ferry/piers/$pier", $headers)->assertNotFound();
        $this->getJson("/events/$target/ferry/sailings/$sailingId", $headers)->assertNotFound();
        $this->deleteJson("/events/$target/ferry/piers/$pier", [], $headers)->assertNotFound();
        $this->deleteJson("/events/$target/ferry/sailings/$sailingId", [], $headers)->assertNotFound();
        $this->deleteJson("/events/$source/ferry/piers/$pier", [], $headers)->assertUnprocessable();
        $this->getJson("/events/$source/ferry/sailings/grouped", $headers)
            ->assertOk()->assertJsonPath('data.OUTBOUND.0.departure_pier.name', 'Central');
        $this->postJson("/events/$target/ferry/copy", ['source_event_id' => $source, 'days_shift' => 2], $headers)->assertNoContent();
        $copied = $this->getJson("/events/$target/ferry/sailings", $headers)->assertOk()->json('data.0');
        $original = $this->getJson("/events/$source/ferry/sailings", $headers)->assertOk()->json('data.0');
        $this->assertSame(
            Carbon::parse($original['departs_at'])->addDays(2)->format('Y-m-d H:i'),
            Carbon::parse($copied['departs_at'])->format('Y-m-d H:i'),
        );
        $this->deleteJson("/events/$source/ferry/sailings/$sailingId", [], $headers)->assertNoContent();
        $this->deleteJson("/events/$source/ferry/piers/$pier", [], $headers)->assertNoContent();
    }

    public function test_read_only_and_event_restricted_members_cannot_modify_or_copy_other_events(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $source = $this->createEvent($accountId, $organizer, 'Source');
        $target = $this->createEvent($accountId, $organizer, 'Target');
        $viewer = $this->addAccountUser($accountId, Role::VIEWER);
        $this->getJson("/events/$target/ferry/piers", $this->headersFor($viewer, $accountId))->assertForbidden();
        $this->postJson("/events/$target/ferry/piers", ['name' => 'No'], $this->headersFor($viewer, $accountId))->assertForbidden();
        $member = $this->addRestrictedAccountUser($accountId, eventIds: [$target]);
        $this->postJson("/events/$target/ferry/copy", ['source_event_id' => $source, 'days_shift' => 0], $this->headersFor($member, $accountId))->assertForbidden();
    }

    public function test_financial_permission_protects_price_on_all_sailing_responses_and_writes(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $event = $this->createEvent($accountId, $organizer);
        $ownerHeaders = $this->headersFor($owner, $accountId);
        $pier = $this->postJson("/events/$event/ferry/piers", [
            'name' => 'Pier', 'colour' => '#123456', 'symbol' => 'circle',
        ], $ownerHeaders)->assertCreated()->json('data.id');
        $data = [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01T10:00:00+00:00',
            'departure_pier_id' => $pier, 'arrival_label' => 'Island', 'capacity' => 20, 'staff_hold' => 0, 'price' => 12,
        ];
        $created = $this->postJson("/events/$event/ferry/sailings", $data, $ownerHeaders)->assertCreated();
        $this->assertEquals(12, $created->json('data.price'));
        $id = $created->json('data.id');
        $editor = $this->addAccountUser($accountId, Role::ORGANIZER);
        $this->setPermissionOverrides($editor, $accountId, ['VIEW_FINANCIALS' => false]);
        $headers = $this->headersFor($editor, $accountId);

        $this->assertArrayNotHasKey('price', $this->getJson("/events/$event/ferry/sailings", $headers)->assertOk()->json('data.0'));
        $this->assertArrayNotHasKey('price', $this->getJson("/events/$event/ferry/sailings/grouped", $headers)->assertOk()->json('data.OUTBOUND.0'));
        $this->assertArrayNotHasKey('price', $this->getJson("/events/$event/ferry/sailings/$id", $headers)->assertOk()->json('data'));
        $this->putJson("/events/$event/ferry/sailings/$id", $data, $headers)->assertUnprocessable();
        unset($data['price']);
        $this->assertArrayNotHasKey('price', $this->putJson("/events/$event/ferry/sailings/$id", $data, $headers)->assertOk()->json('data'));
        $this->assertArrayNotHasKey('price', $this->postJson("/events/$event/ferry/sailings", $data, $headers)->assertCreated()->json('data'));
        $this->assertEquals(12, $this->getJson("/events/$event/ferry/sailings/$id", $this->headersFor($owner, $accountId))->json('data.price'));
    }

    public function test_copy_shifts_event_local_calendar_days_across_daylight_saving(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $source = $this->createEvent($accountId, $organizer, 'Source');
        $target = $this->createEvent($accountId, $organizer, 'Target');
        DB::table('events')->whereIn('id', [$source, $target])->update(['timezone' => 'Europe/London']);
        $headers = $this->headersFor($owner, $accountId);
        $pier = $this->postJson("/events/$source/ferry/piers", [
            'name' => 'Pier', 'colour' => '#123456', 'symbol' => 'circle',
        ], $headers)->assertCreated()->json('data.id');
        $this->postJson("/events/$source/ferry/sailings", [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-03-30T10:00:00+00:00',
            'departure_pier_id' => $pier, 'arrival_label' => 'Island', 'capacity' => 20, 'staff_hold' => 0,
        ], $headers)->assertCreated();
        $this->postJson("/events/$target/ferry/copy", ['source_event_id' => $source, 'days_shift' => 2], $headers)->assertNoContent();
        $this->getJson("/events/$target/ferry/sailings", $headers)
            ->assertJsonPath('data.0.departs_at', '2030-04-01T10:00:00+01:00');
    }
}
