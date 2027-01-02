<?php

namespace HiEvents\Repository;

use HiEvents\Repository\Interfaces\CommunityRulesRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CommunityRulesRepository implements CommunityRulesRepositoryInterface
{
    public function lockEvent(int $eventId): void
    {
        DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
    }

    public function settings(int $eventId): ?object
    {
        return DB::table('event_community_rule_settings')->where('event_id', $eventId)->first();
    }

    public function saveSettings(int $eventId, array $data): object
    {
        DB::table('event_community_rule_settings')->updateOrInsert(
            ['event_id' => $eventId],
            [...$data, 'updated_at' => now(), ...($this->settings($eventId) ? [] : ['created_at' => now()])],
        );

        return $this->settings($eventId);
    }

    public function rules(int $eventId): Collection
    {
        return DB::table('event_community_rules')->where('event_id', $eventId)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
    }

    public function rule(int $eventId, int $ruleId): object
    {
        return DB::table('event_community_rules')->where('event_id', $eventId)->where('id', $ruleId)->whereNull('deleted_at')->first() ?? abort(404);
    }

    public function createRule(int $eventId, array $data): object
    {
        $data = $this->encodeRuleData($data);
        $id = DB::table('event_community_rules')->insertGetId([...$data, 'event_id' => $eventId, 'created_at' => now(), 'updated_at' => now()]);

        return $this->rule($eventId, $id);
    }

    public function updateRule(int $eventId, int $ruleId, array $data): object
    {
        $this->rule($eventId, $ruleId);
        $data = $this->encodeRuleData($data);
        DB::table('event_community_rules')->where('event_id', $eventId)->where('id', $ruleId)->whereNull('deleted_at')->update([...$data, 'updated_at' => now()]);

        return $this->rule($eventId, $ruleId);
    }

    public function deleteRule(int $eventId, int $ruleId): void
    {
        $this->rule($eventId, $ruleId);
        DB::table('event_community_rules')->where('event_id', $eventId)->where('id', $ruleId)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    public function deleteRules(int $eventId): void
    {
        DB::table('event_community_rules')->where('event_id', $eventId)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    private function encodeRuleData(array $data): array
    {
        if (is_array($data['quiz_options'] ?? null)) {
            $data['quiz_options'] = json_encode($data['quiz_options']);
        }

        return $data;
    }
}
