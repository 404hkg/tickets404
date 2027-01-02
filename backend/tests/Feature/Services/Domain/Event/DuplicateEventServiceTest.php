<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Domain\Event;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Models\User;
use HiEvents\Services\Domain\Event\DuplicateEventService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DuplicateEventServiceTest extends TestCase
{
    use DatabaseTransactions;

    private int $accountId;

    private int $userId;

    private int $organizerId;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->withAccount()->create();
        $this->actingAs($user);
        $this->userId = $user->id;
        $this->accountId = $user->accounts()->first()->id;
        $now = now()->toDateTimeString();

        $this->organizerId = DB::table('organizers')->insertGetId([
            'account_id' => $this->accountId,
            'name' => 'Duplicate Organizer',
            'email' => 'duplicate-organizer@example.test',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('organizer_settings')->insert([
            'organizer_id' => $this->organizerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_refund_policy_duplication_is_independent_of_settings_and_preserves_ticket_quantity(): void
    {
        $eventId = $this->insertEvent();
        DB::table('events')->where('id', $eventId)->update([
            'refund_policy' => '<p>Refunds within 7 days</p>',
            'require_refund_policy_acknowledgement' => true,
            'ticket_quantity_available' => 42,
        ]);

        $copied = $this->duplicate($eventId, duplicateSettings: false, duplicateRefundPolicy: true);
        $omitted = $this->duplicate($eventId, duplicateSettings: true, duplicateRefundPolicy: false);
        $default = $this->duplicate($eventId);

        foreach ([$copied, $default] as $event) {
            $this->assertSame('<p>Refunds within 7 days</p>', $event->getRefundPolicy());
            $this->assertTrue($event->getRequireRefundPolicyAcknowledgement());
            $this->assertSame(42, $event->getTicketQuantityAvailable());
        }

        $this->assertNull($omitted->getRefundPolicy());
        $this->assertFalse($omitted->getRequireRefundPolicyAcknowledgement());
        $this->assertSame(42, $omitted->getTicketQuantityAvailable());
    }

    public function test_duplicating_excludes_occurrences_that_are_past_even_on_the_same_utc_day(): void
    {
        $eventId = $this->insertRecurringEvent();

        $pastTodayStart = now()->utc()->startOfDay()->addSecond();
        $futureStart = now()->utc()->addDay();

        $this->insertOccurrence($eventId, $pastTodayStart->toDateTimeString());
        $this->insertOccurrence($eventId, $futureStart->toDateTimeString());

        $newEvent = $this->duplicate($eventId);

        $clonedStartDates = DB::table('event_occurrences')
            ->where('event_id', $newEvent->getId())
            ->whereNull('deleted_at')
            ->pluck('start_date')
            ->map(fn ($date) => (string) $date)
            ->all();

        $this->assertContains($futureStart->toDateTimeString(), $clonedStartDates, 'The future occurrence must be cloned');
        $this->assertNotContains($pastTodayStart->toDateTimeString(), $clonedStartDates, 'A same-UTC-day but already-past occurrence must not be cloned');
    }

    public function test_product_and_price_sale_dates_keep_the_same_instant_in_a_non_utc_event(): void
    {
        $eventId = $this->insertEvent(timezone: 'America/New_York');
        $categoryId = $this->insertCategory($eventId, 'Tickets', 1);
        $productId = $this->insertProduct($eventId, $categoryId, [
            'sale_start_date' => '2030-03-01 14:00:00',
            'sale_end_date' => '2030-03-10 22:30:00',
        ]);
        $this->insertPrice($productId, [
            'sale_start_date' => '2030-03-02 09:00:00',
            'sale_end_date' => '2030-03-09 18:00:00',
        ]);

        $newEvent = $this->duplicate($eventId, duplicateProducts: true);

        $newProduct = DB::table('products')->where('event_id', $newEvent->getId())->first();
        $this->assertSame('2030-03-01 14:00:00', $newProduct->sale_start_date);
        $this->assertSame('2030-03-10 22:30:00', $newProduct->sale_end_date);

        $newPrice = DB::table('product_prices')->where('product_id', $newProduct->id)->first();
        $this->assertSame('2030-03-02 09:00:00', $newPrice->sale_start_date);
        $this->assertSame('2030-03-09 18:00:00', $newPrice->sale_end_date);
    }

    public function test_promo_code_expiry_keeps_the_same_instant_in_a_non_utc_event(): void
    {
        $eventId = $this->insertEvent(timezone: 'America/New_York');
        DB::table('promo_codes')->insert([
            'event_id' => $eventId,
            'code' => 'earlybird',
            'discount' => 10,
            'discount_type' => 'PERCENTAGE',
            'expiry_date' => '2030-03-01 14:00:00',
            'applicable_product_ids' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newEvent = $this->duplicate($eventId, duplicatePromoCodes: true);

        $this->assertSame(
            '2030-03-01 14:00:00',
            Carbon::parse(DB::table('promo_codes')->where('event_id', $newEvent->getId())->value('expiry_date'))->utc()->toDateTimeString(),
        );
    }

    public function test_product_categories_keep_their_order(): void
    {
        $eventId = $this->insertEvent();
        $this->insertCategory($eventId, 'Second', 2);
        $this->insertCategory($eventId, 'First', 1);
        $this->insertCategory($eventId, 'Third', 3);

        $newEvent = $this->duplicate($eventId, duplicateProducts: true);

        $this->assertSame(
            ['First', 'Second', 'Third'],
            DB::table('product_categories')
                ->where('event_id', $newEvent->getId())
                ->orderBy('order')
                ->orderBy('id')
                ->pluck('name')
                ->all(),
        );
        $this->assertSame(
            [1, 2, 3],
            DB::table('product_categories')->where('event_id', $newEvent->getId())->orderBy('order')->pluck('order')->all(),
        );
    }

    public function test_questions_keep_their_description_and_order(): void
    {
        $eventId = $this->insertEvent();
        $categoryId = $this->insertCategory($eventId, 'Tickets', 1);
        $productId = $this->insertProduct($eventId, $categoryId);
        $this->insertPrice($productId);

        $this->insertQuestion($eventId, 'Dietary needs', 'PRODUCT', 2, '<p>Tell us about allergies</p>', $productId);
        $this->insertQuestion($eventId, 'Company', 'ORDER', 3, '<p>Where you work</p>');
        $this->insertQuestion($eventId, 'T-shirt size', 'PRODUCT', 1, '<p>Unisex sizes</p>', $productId);

        $newEvent = $this->duplicate($eventId, duplicateProducts: true, duplicateQuestions: true);

        $questions = DB::table('questions')
            ->where('event_id', $newEvent->getId())
            ->orderBy('order')
            ->get(['title', 'description', 'order']);

        $this->assertSame(['T-shirt size', 'Dietary needs', 'Company'], $questions->pluck('title')->all());
        $this->assertSame(
            ['<p>Unisex sizes</p>', '<p>Tell us about allergies</p>', '<p>Where you work</p>'],
            $questions->pluck('description')->all(),
        );
        $this->assertSame([1, 2, 3], $questions->pluck('order')->all());
    }

    public function test_follow_up_questions_point_at_the_duplicated_parent(): void
    {
        $eventId = $this->insertEvent();
        $categoryId = $this->insertCategory($eventId, 'Tickets', 1);
        $productId = $this->insertProduct($eventId, $categoryId);
        $this->insertPrice($productId);

        $parentId = DB::table('questions')->insertGetId([
            'event_id' => $eventId,
            'title' => 'Healthcare professional?',
            'type' => 'RADIO',
            'options' => json_encode(['Yes', 'No']),
            'belongs_to' => 'ORDER',
            'required' => true,
            'order' => 1,
            'disqualifying_options' => json_encode(['No']),
            'disqualification_message' => 'Healthcare professionals only.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('questions')->insert([
            'event_id' => $eventId,
            'title' => 'Registration number',
            'type' => 'SINGLE_LINE_TEXT',
            'belongs_to' => 'ORDER',
            'order' => 2,
            'condition_question_id' => $parentId,
            'condition_values' => json_encode(['Yes']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newEvent = $this->duplicate($eventId, duplicateProducts: true, duplicateQuestions: true);

        $questions = DB::table('questions')->where('event_id', $newEvent->getId())->orderBy('order')->get();
        [$newParent, $newFollowUp] = $questions->all();

        $this->assertSame($newParent->id, $newFollowUp->condition_question_id);
        $this->assertSame(['Yes'], json_decode($newFollowUp->condition_values, true));
        $this->assertSame(['No'], json_decode($newParent->disqualifying_options, true));
        $this->assertSame('Healthcare professionals only.', $newParent->disqualification_message);
    }

    public function test_event_email_templates_are_copied(): void
    {
        $eventId = $this->insertEvent();
        $this->insertEmailTemplate($eventId, 'order_confirmation', 'Thanks {{ order.first_name }}', true);
        $this->insertEmailTemplate($eventId, 'attendee_ticket', 'Your ticket', false);
        $this->insertEmailTemplate(null, 'order_confirmation', 'Organizer default', true);

        $newEvent = $this->duplicate($eventId, duplicateEmailTemplates: true);

        $copied = DB::table('email_templates')
            ->where('event_id', $newEvent->getId())
            ->orderBy('template_type')
            ->get();

        $this->assertCount(2, $copied);
        $this->assertSame(['attendee_ticket', 'order_confirmation'], $copied->pluck('template_type')->all());
        $this->assertSame(['Your ticket', 'Thanks {{ order.first_name }}'], $copied->pluck('subject')->all());
        $this->assertSame([false, true], $copied->pluck('is_active')->all());
        $this->assertSame($this->accountId, $copied->first()->account_id);
        $this->assertNull($copied->first()->organizer_id);
        $this->assertSame('{"label":"View order","url_token":"order.url"}', $copied->last()->cta);
    }

    public function test_event_email_templates_are_skipped_when_not_requested(): void
    {
        $eventId = $this->insertEvent();
        $this->insertEmailTemplate($eventId, 'order_confirmation', 'Thanks', true);

        $newEvent = $this->duplicate($eventId, duplicateEmailTemplates: false);

        $this->assertSame(0, DB::table('email_templates')->where('event_id', $newEvent->getId())->count());
    }

    public function test_cover_image_and_ticket_logo_keep_their_metadata(): void
    {
        $eventId = $this->insertEvent();
        $this->insertImage($eventId, 'EVENT_COVER');
        $this->insertImage($eventId, 'TICKET_LOGO');

        $newEvent = $this->duplicate($eventId, duplicateEventCoverImage: true, duplicateTicketLogo: true);

        $images = DB::table('images')
            ->where('entity_type', EventDomainObject::class)
            ->where('entity_id', $newEvent->getId())
            ->orderBy('type')
            ->get();

        $this->assertSame(['EVENT_COVER', 'TICKET_LOGO'], $images->pluck('type')->all());
        foreach ($images as $image) {
            $this->assertSame($this->accountId, $image->account_id);
            $this->assertSame(1600, $image->width);
            $this->assertSame(900, $image->height);
            $this->assertSame('#336699', $image->avg_colour);
            $this->assertSame('data:image/webp;base64,AAAA', $image->lqip_base64);
        }
    }

    public function test_check_in_list_for_a_date_that_is_not_copied_is_skipped(): void
    {
        $eventId = $this->insertRecurringEvent();
        $pastOccurrenceId = $this->insertOccurrence($eventId, now()->utc()->subDays(3)->toDateTimeString());
        $futureOccurrenceId = $this->insertOccurrence($eventId, now()->utc()->addDays(3)->toDateTimeString());
        $categoryId = $this->insertCategory($eventId, 'Tickets', 1);
        $productId = $this->insertProduct($eventId, $categoryId);
        $this->insertPrice($productId);

        $this->insertCheckInList($eventId, 'Past night door', $pastOccurrenceId, $productId);
        $this->insertCheckInList($eventId, 'Next night door', $futureOccurrenceId, $productId);
        $this->insertCheckInList($eventId, 'Every night', null, $productId);

        $newEvent = $this->duplicate($eventId, duplicateProducts: true, duplicateCheckInLists: true, duplicateOccurrences: true);

        $lists = DB::table('check_in_lists')
            ->where('event_id', $newEvent->getId())
            ->where('is_system_default', false)
            ->orderBy('name')
            ->get(['name', 'event_occurrence_id']);

        $this->assertSame(['Every night', 'Next night door'], $lists->pluck('name')->all());
        $this->assertNull($lists->first()->event_occurrence_id);
        $this->assertNotNull($lists->last()->event_occurrence_id);
    }

    public function test_ferry_sailings_and_community_rules_are_duplicated_without_guest_state(): void
    {
        $eventId = $this->insertEvent();
        $sourceStart = now()->utc()->addDays(10);
        $targetStart = now()->utc()->addDays(20);
        $this->insertOccurrence($eventId, $sourceStart->toDateTimeString());

        DB::table('events')->where('id', $eventId)->update([
            'ferry_refund_window_hours' => 48,
            'ferry_change_cutoff_hours' => 6,
        ]);
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $eventId,
            'name' => 'Harbor Pier',
            'short_description' => 'Main dock',
            'colour' => '#123456',
            'symbol' => 'anchor',
            'sort_order' => 2,
            'is_tbc' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deletedPierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $eventId,
            'name' => 'Retired Pier',
            'colour' => '#654321',
            'symbol' => 'anchor',
            'deleted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_ferry_sailings')->insert([
            'event_id' => $eventId,
            'direction' => 'INBOUND',
            'departs_at' => $sourceStart->copy()->addHours(6)->toDateTimeString(),
            'departure_pier_id' => $deletedPierId,
            'arrival_label' => 'Harbor',
            'capacity' => 80,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => $sourceStart->copy()->addHours(2)->toDateTimeString(),
            'arrives_at' => $sourceStart->copy()->addHours(3)->toDateTimeString(),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'boat_name' => 'Sea Star',
            'capacity' => 80,
            'staff_hold' => 4,
            'description' => 'Bring a jacket',
            'price' => 12.50,
            'is_hidden' => true,
            'sort_order' => 3,
            'min_passengers' => 5,
            'confirmation_deadline_at' => $sourceStart->copy()->subDay()->toDateTimeString(),
            'confirmation_status' => 'CANCELLED_NOT_MET',
            'include_processing_fee_on_refund' => false,
            'refund_window_hours' => 24,
            'change_cutoff_hours' => 3,
            'manifest_locked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([0, null] as $minimum) {
            DB::table('event_ferry_sailings')->insert([
                'event_id' => $eventId,
                'direction' => 'INBOUND',
                'departs_at' => $sourceStart->copy()->addHours(4)->toDateTimeString(),
                'departure_pier_id' => $pierId,
                'arrival_label' => 'Harbor',
                'capacity' => 80,
                'min_passengers' => $minimum,
                'confirmation_status' => 'CANCELLED_NOT_MET',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 4,
            'phrase_mode' => 'PER_RULE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_community_rules')->insert([
            'event_id' => $eventId,
            'title' => 'Leave no trace',
            'body' => 'Pack out what you bring.',
            'short_reminder' => 'Take your rubbish with you.',
            'is_group_only' => true,
            'is_active' => false,
            'sort_order' => 4,
            'version' => 3,
            'confirmation_phrase' => 'I will pack out',
            'quiz_question' => 'Where should rubbish go?',
            'quiz_options' => json_encode(['In the bin', 'On the path']),
            'quiz_correct_answer' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $categoryId = $this->insertCategory($eventId, 'Tickets', 1);
        $productId = $this->insertProduct($eventId, $categoryId);
        $priceId = $this->insertPrice($productId);
        $occurrenceId = DB::table('event_occurrences')->where('event_id', $eventId)->value('id');
        $orderId = DB::table('orders')->insertGetId([
            'short_id' => 'ord_'.uniqid(),
            'event_id' => $eventId,
            'currency' => 'USD',
            'status' => 'COMPLETED',
            'public_id' => 'PUB_'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $attendeeId = DB::table('attendees')->insertGetId([
            'short_id' => 'att_'.uniqid(),
            'email' => 'ferry-attendee@example.test',
            'order_id' => $orderId,
            'product_id' => $productId,
            'product_price_id' => $priceId,
            'event_id' => $eventId,
            'event_occurrence_id' => $occurrenceId,
            'public_id' => 'ATT_'.uniqid(),
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $eventId,
            'order_id' => $orderId,
            'attendee_id' => $attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $sailingId,
            'price' => 12.50,
            'status' => 'CONFIRMED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_community_rule_agreements')->insert([
            'event_id' => $eventId,
            'order_id' => $orderId,
            'rules_version' => 4,
            'confirmation_phrase' => 'I agree',
            'is_group_order' => false,
            'agreed_rule_ids' => json_encode([]),
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ferry_waitlist_entries')->insert([
            'event_id' => $eventId,
            'ferry_sailing_id' => $sailingId,
            'order_id' => $orderId,
            'attendee_ids' => json_encode([$attendeeId]),
            'email' => 'ferry-attendee@example.test',
            'token_hash' => str_repeat('a', 64),
            'manage_token_encrypted' => 'encrypted-token',
            'preference' => 'ANY',
            'status' => 'WAITING',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newEvent = $this->duplicate(
            $eventId,
            duplicateFerrySailings: true,
            duplicateCommunityRules: true,
            startDate: $targetStart->toDateTimeString(),
        );

        $newPier = DB::table('event_ferry_piers')
            ->where('event_id', $newEvent->getId())
            ->where('name', 'Harbor Pier')
            ->first();
        $newSailing = DB::table('event_ferry_sailings')
            ->where('event_id', $newEvent->getId())
            ->where('boat_name', 'Sea Star')
            ->first();
        $this->assertNotSame($pierId, $newPier->id);
        $this->assertSame($newPier->id, $newSailing->departure_pier_id);
        $this->assertSame($targetStart->copy()->addHours(2)->toDateTimeString(), $newSailing->departs_at);
        $this->assertSame($targetStart->copy()->addHours(3)->toDateTimeString(), $newSailing->arrives_at);
        $this->assertSame($targetStart->copy()->subDay()->toDateTimeString(), $newSailing->confirmation_deadline_at);
        $this->assertSame('PROVISIONAL', $newSailing->confirmation_status);
        $this->assertFalse((bool) $newSailing->manifest_locked);
        $this->assertSame('Sea Star', $newSailing->boat_name);
        $this->assertSame(80, $newSailing->capacity);
        $this->assertSame(
            'CONFIRMED',
            DB::table('event_ferry_sailings')->where('event_id', $newEvent->getId())->where('min_passengers', 0)->value('confirmation_status'),
        );
        $this->assertSame(
            'CONFIRMED',
            DB::table('event_ferry_sailings')->where('event_id', $newEvent->getId())->whereNull('min_passengers')->value('confirmation_status'),
        );
        $clonedRetiredPier = DB::table('event_ferry_piers')
            ->where('event_id', $newEvent->getId())
            ->where('name', 'Retired Pier')
            ->first();
        $this->assertNotNull($clonedRetiredPier->deleted_at);
        $this->assertSame(
            $clonedRetiredPier->id,
            DB::table('event_ferry_sailings')
                ->where('event_id', $newEvent->getId())
                ->where('departure_pier_id', $clonedRetiredPier->id)
                ->value('departure_pier_id'),
        );
        $this->assertSame(48, DB::table('events')->where('id', $newEvent->getId())->value('ferry_refund_window_hours'));
        $this->assertSame(6, DB::table('events')->where('id', $newEvent->getId())->value('ferry_change_cutoff_hours'));

        $newSettings = DB::table('event_community_rule_settings')->where('event_id', $newEvent->getId())->first();
        $newRule = DB::table('event_community_rules')->where('event_id', $newEvent->getId())->first();
        $this->assertSame('PER_RULE', $newSettings->phrase_mode);
        $this->assertSame(4, $newSettings->rules_version);
        $this->assertSame('Leave no trace', $newRule->title);
        $this->assertFalse((bool) $newRule->is_active);
        $this->assertSame('I will pack out', $newRule->confirmation_phrase);
        $this->assertSame('Where should rubbish go?', $newRule->quiz_question);
        $this->assertSame(['In the bin', 'On the path'], json_decode($newRule->quiz_options, true));
        $this->assertSame(0, (int) $newRule->quiz_correct_answer);
        $this->assertSame(0, DB::table('attendee_ferry_bookings')->where('event_id', $newEvent->getId())->count());
        $this->assertSame(0, DB::table('ferry_waitlist_entries')->where('event_id', $newEvent->getId())->count());
        $this->assertSame(0, DB::table('order_community_rule_agreements')->where('event_id', $newEvent->getId())->count());
    }

    public function test_recurring_event_ferry_sailing_times_are_not_shifted(): void
    {
        $eventId = $this->insertRecurringEvent();
        $sailingTime = now()->utc()->addDays(15)->setTime(18, 30);
        $this->insertOccurrence($eventId, $sailingTime->toDateTimeString());
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $eventId,
            'name' => 'Pier',
            'colour' => '#123456',
            'symbol' => 'anchor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_ferry_sailings')->insert([
            'event_id' => $eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => $sailingTime->copy()->addHours(1)->toDateTimeString(),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => 80,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newEvent = $this->duplicate(
            $eventId,
            duplicateFerrySailings: true,
            startDate: now()->utc()->addDays(45)->toDateTimeString(),
        );

        $newSailing = DB::table('event_ferry_sailings')->where('event_id', $newEvent->getId())->first();
        $this->assertSame($sailingTime->copy()->addHours(1)->toDateTimeString(), $newSailing->departs_at);
        $this->assertSame('RECURRING', $newEvent->getType());
        $this->assertSame(
            $sailingTime->toDateTimeString(),
            DB::table('event_occurrences')->where('event_id', $newEvent->getId())->value('start_date'),
        );
    }

    public function test_ferry_sailing_times_shift_by_utc_occurrence_offset_across_dst(): void
    {
        $eventId = $this->insertEvent(timezone: 'America/New_York');
        $sourceStart = Carbon::parse('2030-03-08 14:00:00', 'UTC');
        $this->insertOccurrence($eventId, $sourceStart->toDateTimeString());
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $eventId,
            'name' => 'Pier',
            'colour' => '#123456',
            'symbol' => 'anchor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_ferry_sailings')->insert([
            'event_id' => $eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => '2030-03-08 11:00:00',
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => 80,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newEvent = $this->duplicate(
            $eventId,
            duplicateFerrySailings: true,
            startDate: '2030-03-10 09:00:00',
        );

        $this->assertSame(
            '2030-03-10 13:00:00',
            DB::table('event_occurrences')->where('event_id', $newEvent->getId())->value('start_date'),
        );
        $this->assertSame(
            '2030-03-10 11:00:00',
            DB::table('event_ferry_sailings')->where('event_id', $newEvent->getId())->value('departs_at'),
        );
    }

    public function test_payment_and_invoicing_settings_are_copied_without_other_settings(): void
    {
        $eventId = $this->insertEventWithPaymentSettings();

        $copy = $this->duplicate($eventId, duplicatePaymentSettings: true);
        DB::table('events')->where('id', $eventId)->update(['deleted_at' => now()]);

        $settings = DB::table('event_settings')->where('event_id', $copy->getId())->first();
        $this->assertSame(['STRIPE', 'OFFLINE'], json_decode($settings->payment_providers, true));
        $this->assertSame('<p>Pay by FPS</p>', $settings->offline_payment_instructions);
        $this->assertSame('1234567', $settings->fps_proxy_value);
        $this->assertSame('https://example.test/payme.png', $settings->payme_qr_image_url);
        $this->assertTrue($settings->enable_invoicing);
        $this->assertSame('ACME-', $settings->invoice_prefix);
        $this->assertNotSame('Source support', $settings->support_email);
    }

    public function test_payment_and_invoicing_settings_can_be_left_out_of_copied_settings(): void
    {
        $eventId = $this->insertEventWithPaymentSettings();

        $copy = $this->duplicate($eventId, duplicateSettings: true, duplicatePaymentSettings: false);

        $settings = DB::table('event_settings')->where('event_id', $copy->getId())->first();
        $this->assertSame(['STRIPE'], json_decode($settings->payment_providers, true));
        $this->assertNull($settings->offline_payment_instructions);
        $this->assertNull($settings->fps_proxy_value);
        $this->assertNull($settings->payme_qr_image_url);
        $this->assertFalse($settings->enable_invoicing);
        $this->assertSame('Duplicate Organizer', $settings->organization_name);
        $this->assertSame('source-support@example.test', $settings->support_email);
    }

    public function test_payment_and_invoicing_settings_follow_settings_when_not_specified(): void
    {
        $eventId = $this->insertEventWithPaymentSettings();

        $copy = $this->duplicate($eventId, duplicateSettings: true);

        $this->assertSame('1234567', DB::table('event_settings')->where('event_id', $copy->getId())->value('fps_proxy_value'));
    }

    private function insertEventWithPaymentSettings(): int
    {
        $eventId = $this->insertEvent();
        DB::table('event_settings')->insert([
            'event_id' => $eventId,
            'support_email' => 'source-support@example.test',
            'payment_providers' => json_encode(['STRIPE', 'OFFLINE']),
            'offline_payment_instructions' => '<p>Pay by FPS</p>',
            'fps_qr_enabled' => true,
            'fps_proxy_type' => 'FPS_ID',
            'fps_proxy_value' => '1234567',
            'payme_qr_image_url' => 'https://example.test/payme.png',
            'enable_invoicing' => true,
            'invoice_prefix' => 'ACME-',
            'organization_name' => 'Acme Ltd',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $eventId;
    }

    private function duplicate(
        int $eventId,
        bool $duplicateProducts = false,
        bool $duplicateQuestions = false,
        bool $duplicateCheckInLists = false,
        bool $duplicateEventCoverImage = false,
        bool $duplicateTicketLogo = false,
        bool $duplicateOccurrences = true,
        bool $duplicateEmailTemplates = false,
        bool $duplicatePromoCodes = false,
        bool $duplicateFerrySailings = false,
        bool $duplicateCommunityRules = false,
        ?string $startDate = null,
        bool $duplicateSettings = false,
        ?bool $duplicatePaymentSettings = null,
        bool $duplicateRefundPolicy = true,
    ): EventDomainObject {
        return $this->app->make(DuplicateEventService::class)->duplicateEvent(
            eventId: (string) $eventId,
            accountId: (string) $this->accountId,
            title: 'Duplicated event',
            startDate: $startDate ?? now()->utc()->addDays(10)->toDateTimeString(),
            duplicateProducts: $duplicateProducts,
            duplicateQuestions: $duplicateQuestions,
            duplicateSettings: $duplicateSettings,
            duplicatePromoCodes: $duplicatePromoCodes,
            duplicateCapacityAssignments: false,
            duplicateCheckInLists: $duplicateCheckInLists,
            duplicateEventCoverImage: $duplicateEventCoverImage,
            duplicateTicketLogo: $duplicateTicketLogo,
            duplicateWebhooks: false,
            duplicateAffiliates: false,
            duplicateOccurrences: $duplicateOccurrences,
            duplicateLineup: false,
            duplicateEmailTemplates: $duplicateEmailTemplates,
            duplicateFerrySailings: $duplicateFerrySailings,
            duplicateCommunityRules: $duplicateCommunityRules,
            duplicatePaymentSettings: $duplicatePaymentSettings,
            duplicateRefundPolicy: $duplicateRefundPolicy,
        );
    }

    private function insertEvent(string $timezone = 'UTC'): int
    {
        $now = now()->toDateTimeString();

        return DB::table('events')->insertGetId([
            'title' => 'Source event',
            'status' => 'DRAFT',
            'type' => 'SINGLE',
            'account_id' => $this->accountId,
            'user_id' => $this->userId,
            'organizer_id' => $this->organizerId,
            'currency' => 'USD',
            'timezone' => $timezone,
            'short_id' => 'evt_'.uniqid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function insertRecurringEvent(): int
    {
        $now = now()->toDateTimeString();

        return DB::table('events')->insertGetId([
            'title' => 'Recurring source event',
            'status' => 'DRAFT',
            'type' => 'RECURRING',
            'recurrence_rule' => json_encode([
                'range' => ['type' => 'count', 'count' => 2, 'start' => now()->utc()->toDateString()],
                'interval' => 1,
                'frequency' => 'weekly',
                'days_of_week' => ['monday'],
                'times_of_day' => ['19:00'],
            ]),
            'account_id' => $this->accountId,
            'user_id' => $this->userId,
            'organizer_id' => $this->organizerId,
            'currency' => 'USD',
            'timezone' => 'UTC',
            'short_id' => 'evt_'.uniqid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function insertOccurrence(int $eventId, string $startDate): int
    {
        $now = now()->toDateTimeString();

        return DB::table('event_occurrences')->insertGetId([
            'short_id' => 'occ_'.uniqid(),
            'event_id' => $eventId,
            'start_date' => $startDate,
            'end_date' => null,
            'status' => 'ACTIVE',
            'used_capacity' => 0,
            'is_overridden' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function insertCategory(int $eventId, string $name, int $order): int
    {
        return DB::table('product_categories')->insertGetId([
            'event_id' => $eventId,
            'name' => $name,
            'order' => $order,
            'is_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(int $eventId, int $categoryId, array $attributes = []): int
    {
        return DB::table('products')->insertGetId(array_merge([
            'title' => 'General admission',
            'event_id' => $eventId,
            'product_category_id' => $categoryId,
            'type' => 'PAID',
            'product_type' => 'TICKET',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    private function insertPrice(int $productId, array $attributes = []): int
    {
        return DB::table('product_prices')->insertGetId(array_merge([
            'product_id' => $productId,
            'price' => 10.00,
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    private function insertQuestion(
        int $eventId,
        string $title,
        string $belongsTo,
        int $order,
        string $description,
        ?int $productId = null,
    ): void {
        $questionId = DB::table('questions')->insertGetId([
            'event_id' => $eventId,
            'title' => $title,
            'type' => 'SINGLE_LINE_TEXT',
            'belongs_to' => $belongsTo,
            'required' => false,
            'is_hidden' => false,
            'order' => $order,
            'description' => $description,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($productId !== null) {
            DB::table('product_questions')->insert([
                'product_id' => $productId,
                'question_id' => $questionId,
            ]);
        }
    }

    private function insertEmailTemplate(?int $eventId, string $type, string $subject, bool $isActive): void
    {
        DB::table('email_templates')->insert([
            'account_id' => $this->accountId,
            'organizer_id' => $eventId === null ? $this->organizerId : null,
            'event_id' => $eventId,
            'template_type' => $type,
            'subject' => $subject,
            'body' => '<p>Body for '.$type.'</p>',
            'cta' => json_encode(['label' => 'View order', 'url_token' => 'order.url']),
            'engine' => 'liquid',
            'is_active' => $isActive,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertImage(int $eventId, string $type): void
    {
        DB::table('images')->insert([
            'account_id' => $this->accountId,
            'entity_id' => $eventId,
            'entity_type' => EventDomainObject::class,
            'type' => $type,
            'filename' => 'cover.webp',
            'disk' => 'public',
            'path' => 'event_images/cover.webp',
            'size' => 1234,
            'mime_type' => 'image/webp',
            'width' => 1600,
            'height' => 900,
            'avg_colour' => '#336699',
            'lqip_base64' => 'data:image/webp;base64,AAAA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCheckInList(int $eventId, string $name, ?int $occurrenceId, int $productId): void
    {
        $listId = DB::table('check_in_lists')->insertGetId([
            'short_id' => 'cil_'.uniqid(),
            'event_id' => $eventId,
            'event_occurrence_id' => $occurrenceId,
            'name' => $name,
            'is_system_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_check_in_lists')->insert([
            'product_id' => $productId,
            'check_in_list_id' => $listId,
        ]);
    }
}
