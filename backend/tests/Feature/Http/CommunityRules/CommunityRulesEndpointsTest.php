<?php

namespace Tests\Feature\Http\CommunityRules;

use HiEvents\DomainObjects\Enums\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\ActsAsAccountUsers;
use Tests\TestCase;

class CommunityRulesEndpointsTest extends TestCase
{
    use ActsAsAccountUsers;
    use DatabaseTransactions;

    public function test_rules_settings_reorder_delete_and_versions(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $event = $this->createEvent($accountId, $organizer, 'Event');
        $other = $this->createEvent($accountId, $organizer, 'Other');
        $headers = $this->headersFor($owner, $accountId);
        $base = "/events/$event/community-rules";
        $rule = ['title' => 'Respect', 'body' => '<p>Be kind</p><script>alert(1)</script>', 'short_reminder' => 'Be kind'];

        $this->getJson($base, $headers)->assertOk()
            ->assertJsonPath('data.settings.rules_version', 1)
            ->assertJsonPath('data.settings.phrase_mode', 'SINGLE')
            ->assertJsonPath('data.settings.confirmation_phrase', "I'll respect the island")
            ->assertJsonPath('data.rules', []);
        $first = $this->postJson($base, $rule, $headers)->assertCreated()
            ->assertJsonPath('data.body', '<p>Be kind</p>')->json('data.id');
        $second = $this->postJson($base, [...$rule, 'title' => 'Another'], $headers)->assertCreated()->json('data.id');
        $this->putJson("$base/reorder", ['rule_ids' => [$second, $second]], $headers)->assertUnprocessable();
        $this->putJson("$base/reorder", ['rule_ids' => [$first]], $headers)->assertUnprocessable();
        $this->putJson("$base/reorder", ['rule_ids' => [$second, $first]], $headers)->assertNoContent();
        $this->getJson($base, $headers)->assertJsonPath('data.rules.0.id', $second)
            ->assertJsonPath('data.settings.rules_version', 4);
        $this->putJson("$base/$first", [...$rule, 'title' => 'Updated'], $headers)
            ->assertOk()->assertJsonPath('data.version', 3);
        $this->putJson("$base/settings", ['is_enabled' => true, 'confirmation_phrase' => 'I agree'], $headers)
            ->assertOk()->assertJsonPath('data.rules_version', 6);
        $this->putJson("$base/$first", [...$rule, 'title' => 'Updated', 'is_group_only' => true, 'is_active' => false], $headers)
            ->assertOk()->assertJsonPath('data.is_group_only', true)->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.version', 4);
        $this->getJson($base, $headers)->assertJsonPath('data.rules.1.is_group_only', true)
            ->assertJsonPath('data.rules.1.is_active', false)->assertJsonPath('data.settings.rules_version', 7);
        $this->putJson("$base/settings", ['is_enabled' => true, 'confirmation_phrase' => 'I agree'], $headers)
            ->assertOk()->assertJsonPath('data.rules_version', 7);
        $this->deleteJson("/events/$other/community-rules/$first", [], $headers)->assertNotFound();
        $this->putJson("/events/$other/community-rules/$first", $rule, $headers)->assertNotFound();
        $this->deleteJson("$base/$first", [], $headers)->assertNoContent();
        $this->getJson($base, $headers)->assertJsonPath('data.settings.rules_version', 8);
        $this->postJson($base, [...$rule, 'title' => str_repeat('x', 121)], $headers)->assertUnprocessable();
        $this->postJson($base, [...$rule, 'short_reminder' => str_repeat('x', 161)], $headers)->assertUnprocessable();
        $this->postJson($base, [...$rule, 'body' => '<script>alert(1)</script>'], $headers)->assertUnprocessable();
        $this->putJson("$base/settings", ['is_enabled' => true, 'confirmation_phrase' => str_repeat('x', 121)], $headers)->assertUnprocessable();
    }

    public function test_per_rule_mode_validates_changes_and_clears_group_phrases(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $event = $this->createEvent($accountId, $organizer, 'Event');
        $headers = $this->headersFor($owner, $accountId);
        $base = "/events/$event/community-rules";
        $rule = ['title' => 'Rule', 'body' => 'Body', 'short_reminder' => 'Reminder'];
        $settings = ['is_enabled' => true, 'confirmation_phrase' => 'Agreed', 'phrase_mode' => 'PER_RULE'];

        $id = $this->postJson($base, $rule, $headers)->assertCreated()->assertJsonPath('data.confirmation_phrase', null)->json('data.id');
        $this->putJson("$base/settings", $settings, $headers)->assertUnprocessable()->assertJsonValidationErrors('confirmation_phrase');
        $this->putJson("$base/$id", [...$rule, 'confirmation_phrase' => '  I agree  '], $headers)
            ->assertOk()->assertJsonPath('data.confirmation_phrase', 'I agree')->assertJsonPath('data.version', 2);
        $this->putJson("$base/settings", $settings, $headers)->assertOk()
            ->assertJsonPath('data.phrase_mode', 'PER_RULE')->assertJsonPath('data.rules_version', 4);
        $this->putJson("$base/settings", $settings, $headers)->assertOk()->assertJsonPath('data.rules_version', 4);
        $this->postJson($base, $rule, $headers)->assertUnprocessable()->assertJsonValidationErrors('confirmation_phrase');
        $this->putJson("$base/$id", [...$rule, 'confirmation_phrase' => '  '], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation_phrase');
        $this->putJson("$base/$id", [...$rule, 'is_group_only' => true], $headers)
            ->assertOk()->assertJsonPath('data.confirmation_phrase', null)->assertJsonPath('data.version', 3);
        $this->putJson("$base/$id", [...$rule, 'is_group_only' => false], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation_phrase');
        $this->putJson("$base/$id", [...$rule, 'is_group_only' => false, 'is_active' => false], $headers)->assertOk();
        $this->putJson("$base/$id", [...$rule, 'is_active' => true], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation_phrase');
        $this->postJson($base, [...$rule, 'is_group_only' => true, 'confirmation_phrase' => 'ignored'], $headers)
            ->assertCreated()->assertJsonPath('data.confirmation_phrase', null);
        $this->putJson("$base/settings", [...$settings, 'phrase_mode' => 'INVALID'], $headers)->assertUnprocessable();
        $this->postJson($base, [...$rule, 'confirmation_phrase' => str_repeat('x', 121)], $headers)->assertUnprocessable();
        $this->getJson($base, $headers)->assertJsonPath('data.rules.0.is_active', false);
    }

    public function test_rule_quiz_is_validated_and_preserved_when_an_update_omits_quiz_fields(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $event = $this->createEvent($accountId, $organizer, 'Event');
        $headers = $this->headersFor($owner, $accountId);
        $base = "/events/$event/community-rules";
        $rule = [
            'title' => 'Respect',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'quiz_question' => 'Which action respects the site?',
            'quiz_options' => ['Read the rules', 'Ignore the rules'],
            'quiz_correct_answer' => 0,
        ];

        $id = $this->postJson($base, $rule, $headers)->assertCreated()
            ->assertJsonPath('data.quiz_question', $rule['quiz_question'])
            ->assertJsonPath('data.quiz_options', $rule['quiz_options'])
            ->assertJsonPath('data.quiz_correct_answer', 0)
            ->json('data.id');
        $this->putJson("$base/settings", [
            'is_enabled' => true,
            'confirmation_phrase' => 'Agreed',
            'phrase_mode' => 'PER_RULE',
        ], $headers)->assertOk();

        $this->putJson("$base/$id", [...$rule, 'title' => 'Updated'], $headers)
            ->assertOk()
            ->assertJsonPath('data.quiz_question', $rule['quiz_question'])
            ->assertJsonPath('data.quiz_options', $rule['quiz_options'])
            ->assertJsonPath('data.quiz_correct_answer', 0);
        $this->putJson("$base/$id", [
            ...$rule,
            'quiz_options' => ['Same', ' same '],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('quiz_options');
        $this->putJson("$base/$id", [
            ...$rule,
            'quiz_options' => ['Only one'],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('quiz_options');
        $this->putJson("$base/$id", [
            ...$rule,
            'quiz_correct_answer' => 2,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('quiz_correct_answer');
    }

    public function test_copy_preserves_per_rule_phrases_and_destination_versions(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $source = $this->createEvent($accountId, $organizer, 'Source');
        $target = $this->createEvent($accountId, $organizer, 'Target');
        $headers = $this->headersFor($owner, $accountId);
        $src = "/events/$source/community-rules";
        $dst = "/events/$target/community-rules";
        $rule = ['title' => 'Rule', 'body' => 'Body', 'short_reminder' => 'Reminder', 'confirmation_phrase' => 'Yes'];

        $this->postJson($src, $rule, $headers)->assertCreated();
        $this->putJson("$src/settings", ['is_enabled' => true, 'confirmation_phrase' => 'Global', 'phrase_mode' => 'PER_RULE'], $headers)->assertOk();
        $this->postJson($dst, $rule, $headers)->assertCreated();
        $this->postJson("$dst/copy", ['source_event_id' => $source], $headers)->assertNoContent();
        $this->getJson($dst, $headers)->assertJsonPath('data.settings.phrase_mode', 'PER_RULE')
            ->assertJsonPath('data.settings.rules_version', 3)->assertJsonPath('data.rules.0.version', 3)
            ->assertJsonPath('data.rules.0.confirmation_phrase', 'Yes');
    }

    public function test_copy_replaces_destination_and_respects_both_event_authorizations(): void
    {
        [$owner, $accountId] = $this->createAccountOwner();
        $organizer = $this->createOrganizer($accountId, 'Organizer');
        $source = $this->createEvent($accountId, $organizer, 'Source');
        $target = $this->createEvent($accountId, $organizer, 'Target');
        $headers = $this->headersFor($owner, $accountId);
        $src = "/events/$source/community-rules";
        $dst = "/events/$target/community-rules";
        $rule = ['title' => 'Rule', 'body' => 'Body', 'short_reminder' => 'Reminder'];
        $this->postJson($src, $rule, $headers)->assertCreated();
        $this->putJson("$src/settings", ['is_enabled' => true, 'confirmation_phrase' => 'Agreed'], $headers)->assertOk();
        $this->postJson($dst, [...$rule, 'title' => 'Old'], $headers)->assertCreated();
        $this->postJson("$dst/copy", ['source_event_id' => $target], $headers)->assertUnprocessable();
        $this->postJson("$dst/copy", ['source_event_id' => $source], $headers)->assertNoContent();
        $this->postJson("$dst/copy", ['source_event_id' => $source], $headers)->assertNoContent();
        $this->getJson($dst, $headers)->assertJsonCount(1, 'data.rules')
            ->assertJsonPath('data.rules.0.title', 'Rule')
            ->assertJsonPath('data.settings.confirmation_phrase', 'Agreed')
            ->assertJsonPath('data.settings.rules_version', 4);
        $viewer = $this->addAccountUser($accountId, Role::VIEWER);
        $this->getJson($dst, $this->headersFor($viewer, $accountId))->assertForbidden();
        $this->postJson($dst, $rule, $this->headersFor($viewer, $accountId))->assertForbidden();
        $member = $this->addRestrictedAccountUser($accountId, eventIds: [$target]);
        $this->postJson("$dst/copy", ['source_event_id' => $source], $this->headersFor($member, $accountId))->assertForbidden();
    }
}
