<?php

namespace Tests\Unit\Services\Domain\CommunityRules;

use HiEvents\Repository\Interfaces\CommunityRulesRepositoryInterface;
use HiEvents\Services\Domain\CommunityRules\CommunityRulesService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class CommunityRulesServiceTest extends TestCase
{
    public function test_copy_locks_in_order_and_preserves_destination_version(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $repository = Mockery::mock(CommunityRulesRepositoryInterface::class);
        $repository->shouldReceive('lockEvent')->once()->with(2)->ordered();
        $repository->shouldReceive('lockEvent')->once()->with(9)->ordered();
        $repository->shouldReceive('settings')->with(9)->andReturn((object) ['is_enabled' => true, 'confirmation_phrase' => 'Yes', 'phrase_mode' => 'PER_RULE', 'rules_version' => 100]);
        $repository->shouldReceive('settings')->with(2)->andReturn((object) ['is_enabled' => false, 'confirmation_phrase' => 'No', 'rules_version' => 7]);
        $repository->shouldReceive('rules')->with(9)->andReturn(collect([(object) [
            'id' => 12, 'title' => 'Title', 'body' => 'Body', 'short_reminder' => 'Reminder',
            'is_group_only' => false, 'is_active' => true, 'confirmation_phrase' => 'Agree', 'sort_order' => 0, 'version' => 3,
            'quiz_question' => 'Question?', 'quiz_options' => '["First","Second"]', 'quiz_correct_answer' => 0,
        ]]));
        $repository->shouldReceive('rules')->with(2)->andReturn(collect([(object) ['version' => 10]]));
        $repository->shouldReceive('deleteRules')->once()->with(2);
        $repository->shouldReceive('createRule')->once()->with(2, Mockery::on(fn ($data) => $data['version'] === 11 && $data['confirmation_phrase'] === 'Agree' && $data['quiz_question'] === 'Question?' && $data['quiz_options'] === ['First', 'Second'] && $data['quiz_correct_answer'] === 0 && ! isset($data['id'])))->andReturn((object) []);
        $repository->shouldReceive('saveSettings')->once()->with(2, ['is_enabled' => true, 'confirmation_phrase' => 'Yes', 'phrase_mode' => 'PER_RULE', 'rules_version' => 8])->andReturn((object) []);

        (new CommunityRulesService($repository))->copy(9, 2);
    }

    public function test_self_copy_is_rejected_without_writes(): void
    {
        $repository = Mockery::mock(CommunityRulesRepositoryInterface::class);
        $this->expectException(ValidationException::class);
        (new CommunityRulesService($repository))->copy(1, 1);
    }

    public function test_per_rule_settings_reject_active_non_group_rule_without_phrase(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $repository = Mockery::mock(CommunityRulesRepositoryInterface::class);
        $repository->shouldReceive('lockEvent')->once()->with(1);
        $repository->shouldReceive('settings')->once()->with(1)->andReturn(null);
        $repository->shouldReceive('rules')->once()->with(1)->andReturn(collect([(object) [
            'id' => 1, 'title' => 'Title', 'body' => 'Body', 'short_reminder' => 'Reminder',
            'is_group_only' => false, 'is_active' => true, 'sort_order' => 0, 'version' => 1,
            'quiz_question' => null, 'quiz_options' => null, 'quiz_correct_answer' => null,
        ]]));
        $this->expectException(ValidationException::class);
        (new CommunityRulesService($repository))->saveSettings(1, [
            'is_enabled' => true, 'confirmation_phrase' => 'Yes', 'phrase_mode' => 'PER_RULE',
        ]);
    }

    public function test_per_rule_creation_rejects_missing_phrase(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $repository = Mockery::mock(CommunityRulesRepositoryInterface::class);
        $repository->shouldReceive('lockEvent')->once()->with(1);
        $repository->shouldReceive('rules')->once()->with(1)->andReturn(collect());
        $repository->shouldReceive('settings')->once()->with(1)->andReturn((object) ['is_enabled' => true, 'phrase_mode' => 'PER_RULE']);
        $this->expectException(ValidationException::class);
        (new CommunityRulesService($repository))->saveRule(1, ['title' => 'Title', 'body' => 'Body', 'short_reminder' => 'Reminder']);
    }
}
