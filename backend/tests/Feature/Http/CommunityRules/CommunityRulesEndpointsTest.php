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
