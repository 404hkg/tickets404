<?php

namespace HiEvents\Services\Domain\CommunityRules;

use HiEvents\Repository\Interfaces\CommunityRulesRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommunityRulesService
{
    public function __construct(private readonly CommunityRulesRepositoryInterface $repository) {}

    public function get(int $eventId): array
    {
        return [
            'settings' => $this->settingsData($this->repository->settings($eventId)),
            'rules' => $this->repository->rules($eventId)->map(fn ($rule) => $this->ruleData($rule))->all(),
        ];
    }

    public function saveSettings(int $eventId, array $data): array
    {
        return DB::transaction(function () use ($eventId, $data) {
            $this->repository->lockEvent($eventId);
            $settings = $this->settingsData($this->repository->settings($eventId));
            $next = [...$settings, ...$data, 'is_enabled' => (bool) $data['is_enabled']];
            if ($next !== $settings) {
                $next['rules_version']++;
                $this->repository->saveSettings($eventId, $next);
            }

            return $next;
        });
    }

    public function saveRule(int $eventId, array $data, ?int $ruleId = null): array
    {
        return DB::transaction(function () use ($eventId, $data, $ruleId) {
            $this->repository->lockEvent($eventId);
            if ($ruleId === null) {
                $rules = $this->repository->rules($eventId);
                $data = [
                    'is_group_only' => false, 'is_active' => true,
                    'sort_order' => $rules->isEmpty() ? 0 : (int) $rules->max('sort_order') + 1,
                    ...$data,
                    'version' => 1,
                ];
                $rule = $this->repository->createRule($eventId, $data);
                $this->bumpVersion($eventId);

                return $this->ruleData($rule);
            }

            $current = $this->ruleData($this->repository->rule($eventId, $ruleId));
            $next = [...$current, ...$data];
            foreach (['is_group_only', 'is_active'] as $field) {
                $next[$field] = (bool) $next[$field];
            }
            $next['sort_order'] = (int) $next['sort_order'];
            if ($next !== $current) {
                unset($next['id']);
                $next['version']++;
                $current = $this->ruleData($this->repository->updateRule($eventId, $ruleId, $next));
                $this->bumpVersion($eventId);
            }

            return $current;
        });
    }

    public function deleteRule(int $eventId, int $ruleId): void
    {
        DB::transaction(function () use ($eventId, $ruleId) {
            $this->repository->lockEvent($eventId);
            $this->repository->deleteRule($eventId, $ruleId);
            $this->bumpVersion($eventId);
        });
    }

    public function reorder(int $eventId, array $ids): void
    {
        DB::transaction(function () use ($eventId, $ids) {
            $this->repository->lockEvent($eventId);
            $rules = $this->repository->rules($eventId)->keyBy('id');
            $existing = $rules->keys()->map(fn ($id) => (int) $id)->all();
            $sorted = array_map('intval', $ids);
            sort($existing);
            sort($sorted);
            if ($existing !== $sorted) {
                throw ValidationException::withMessages(['rule_ids' => __('validation.exists', ['attribute' => 'rule_ids'])]);
            }
            $changed = false;
            foreach ($ids as $position => $id) {
                $rule = $rules->get($id);
                if ((int) $rule->sort_order !== $position) {
                    $this->repository->updateRule($eventId, (int) $id, ['sort_order' => $position, 'version' => (int) $rule->version + 1]);
                    $changed = true;
                }
            }
            if ($changed) {
                $this->bumpVersion($eventId);
            }
        });
    }

    public function copy(int $sourceId, int $targetId): void
    {
        if ($sourceId === $targetId) {
            throw ValidationException::withMessages(['source_event_id' => __('validation.different', ['attribute' => 'source_event_id', 'other' => 'event_id'])]);
        }

        DB::transaction(function () use ($sourceId, $targetId) {
            $ids = [$sourceId, $targetId];
            sort($ids);
            foreach ($ids as $id) {
                $this->repository->lockEvent($id);
            }
            $sourceSettings = $this->settingsData($this->repository->settings($sourceId));
            $targetSettings = $this->settingsData($this->repository->settings($targetId));
            $sourceRules = $this->repository->rules($sourceId);
            $targetRules = $this->repository->rules($targetId);
            $minimumVersion = max($targetSettings['rules_version'] + 1, (int) $targetRules->max('version') + 1);
            $this->repository->deleteRules($targetId);
            foreach ($sourceRules as $rule) {
                $data = $this->ruleData($rule);
                unset($data['id']);
                $data['version'] = max($data['version'], $minimumVersion);
                $this->repository->createRule($targetId, $data);
            }
            $this->repository->saveSettings($targetId, [
                'is_enabled' => $sourceSettings['is_enabled'],
                'confirmation_phrase' => $sourceSettings['confirmation_phrase'],
                'rules_version' => $targetSettings['rules_version'] + 1,
            ]);
        });
    }

    private function bumpVersion(int $eventId): void
    {
        $settings = $this->settingsData($this->repository->settings($eventId));
        $settings['rules_version']++;
        $this->repository->saveSettings($eventId, $settings);
    }

    private function settingsData(?object $settings): array
    {
        return [
            'is_enabled' => $settings ? filter_var($settings->is_enabled, FILTER_VALIDATE_BOOLEAN) : false,
            'confirmation_phrase' => $settings->confirmation_phrase ?? "I'll respect the island",
            'rules_version' => (int) ($settings->rules_version ?? 1),
        ];
    }

    private function ruleData(object $rule): array
    {
        return [
            'id' => (int) $rule->id, 'title' => $rule->title, 'body' => $rule->body,
            'short_reminder' => $rule->short_reminder,
            'is_group_only' => filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN),
            'is_active' => filter_var($rule->is_active, FILTER_VALIDATE_BOOLEAN),
            'sort_order' => (int) $rule->sort_order, 'version' => (int) $rule->version,
        ];
    }
}
