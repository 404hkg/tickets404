<?php

namespace Tests\Feature\Http\Actions\EventSettings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsAccountUsers;
use Tests\TestCase;

class ResaleRefundProcessingFeeSettingTest extends TestCase
{
    use ActsAsAccountUsers;
    use DatabaseTransactions;

    public function test_setting_round_trips_and_omission_preserves_it(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizerId = $this->createOrganizer($accountId);
        DB::table('organizer_settings')->insert(['organizer_id' => $organizerId, 'created_at' => now(), 'updated_at' => now()]);
        $headers = $this->headersFor($owner, $accountId);
        $eventId = $this->postJson('/events', [
            'title' => 'Event',
            'type' => 'SINGLE',
            'organizer_id' => $organizerId,
            'start_date' => '2030-06-14 19:00',
            'currency' => 'EUR',
            'timezone' => 'UTC',
        ], $headers)->assertSuccessful()->json('data.id');
        $url = "/events/$eventId/settings";

        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.resale_refund_include_processing_fee', false);
        $this->assertDatabaseHas('event_settings', ['event_id' => $eventId, 'resale_refund_include_processing_fee' => false]);

        $this->patchJson($url, ['resale_refund_include_processing_fee' => true], $headers)
            ->assertOk()->assertJsonPath('data.resale_refund_include_processing_fee', true);
        $this->assertDatabaseHas('event_settings', ['event_id' => $eventId, 'resale_refund_include_processing_fee' => true]);
        $this->patchJson($url, ['seo_title' => 'Updated'], $headers)
            ->assertOk()->assertJsonPath('data.resale_refund_include_processing_fee', true);

        $settings = $this->getJson($url, $headers)->assertOk()->json('data');
        $settings['require_attendee_details'] = $settings['required_attendee_details'];
        unset($settings['required_attendee_details'], $settings['resale_refund_include_processing_fee']);
        $this->putJson($url, $settings, $headers)->assertOk()->assertJsonPath('data.resale_refund_include_processing_fee', true);

        $settings['resale_refund_include_processing_fee'] = false;
        $this->putJson($url, $settings, $headers)->assertOk()->assertJsonPath('data.resale_refund_include_processing_fee', false);
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.resale_refund_include_processing_fee', false);
        $this->assertDatabaseHas('event_settings', ['event_id' => $eventId, 'resale_refund_include_processing_fee' => false]);
        $this->patchJson($url, ['resale_refund_include_processing_fee' => 'invalid'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['resale_refund_include_processing_fee']);
    }

    public function test_database_default_is_false(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizerId = $this->createOrganizer($accountId);
        DB::table('organizer_settings')->insert(['organizer_id' => $organizerId, 'created_at' => now(), 'updated_at' => now()]);
        $headers = $this->headersFor($owner, $accountId);
        $eventId = $this->postJson('/events', [
            'title' => 'Event',
            'type' => 'SINGLE',
            'organizer_id' => $organizerId,
            'start_date' => '2030-06-14 19:00',
            'currency' => 'EUR',
            'timezone' => 'UTC',
        ], $headers)->assertSuccessful()->json('data.id');

        DB::table('event_settings')->where('event_id', $eventId)->delete();
        DB::table('event_settings')->insert(['event_id' => $eventId, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertDatabaseHas('event_settings', ['event_id' => $eventId, 'resale_refund_include_processing_fee' => false]);
    }
}
