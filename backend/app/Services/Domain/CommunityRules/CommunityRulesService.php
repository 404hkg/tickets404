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
            if ($next['phrase_mode'] === 'PER_RULE') {
                foreach ($this->repository->rules($eventId) as $rule) {
                    $this->validateRulePhrase($this->ruleData($rule));
                }
            }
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
                    'confirmation_phrase' => null,
                    'quiz_question' => null, 'quiz_options' => null, 'quiz_correct_answer' => null,
                    'sort_order' => $rules->isEmpty() ? 0 : (int) $rules->max('sort_order') + 1,
                    ...$data,
                    'version' => 1,
                ];
                $data['is_group_only'] = (bool) $data['is_group_only'];
                $data['is_active'] = (bool) $data['is_active'];
                if ($data['quiz_correct_answer'] !== null) {
                    $data['quiz_correct_answer'] = (int) $data['quiz_correct_answer'];
                }
                if ($data['is_group_only']) {
                    $data['confirmation_phrase'] = null;
                }
                $this->validateRuleQuiz($data);
                if ($this->settingsData($this->repository->settings($eventId))['phrase_mode'] === 'PER_RULE') {
                    $this->validateRulePhrase($data);
                }
                $rule = $this->repository->createRule($eventId, $data);
                $this->bumpVersion($eventId);

                return $this->ruleData($rule);
            }

            $current = $this->ruleData($this->repository->rule($eventId, $ruleId));
            $next = [...$current, ...$data];
            foreach (['is_group_only', 'is_active'] as $field) {
                $next[$field] = (bool) $next[$field];
            }
            if ($next['quiz_correct_answer'] !== null) {
                $next['quiz_correct_answer'] = (int) $next['quiz_correct_answer'];
            }
            $next['sort_order'] = (int) $next['sort_order'];
            if ($next['is_group_only']) {
                $next['confirmation_phrase'] = null;
            }
            $this->validateRuleQuiz($next);
            if ($this->settingsData($this->repository->settings($eventId))['phrase_mode'] === 'PER_RULE') {
                $this->validateRulePhrase($next);
            }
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
                'phrase_mode' => $sourceSettings['phrase_mode'],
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
            'phrase_mode' => $settings->phrase_mode ?? 'SINGLE',
            'rules_version' => (int) ($settings->rules_version ?? 1),
        ];
    }

    private function ruleData(object $rule): array
    {
        $quizOptions = $rule->quiz_options ?? null;
        if (is_string($quizOptions)) {
            $quizOptions = json_decode($quizOptions, true);
        }

        return [
            'id' => (int) $rule->id, 'title' => $rule->title, 'body' => $rule->body,
            'short_reminder' => $rule->short_reminder,
            'confirmation_phrase' => $rule->confirmation_phrase ?? null,
            'quiz_question' => $rule->quiz_question ?? null,
            'quiz_options' => is_array($quizOptions) ? $quizOptions : null,
            'quiz_correct_answer' => $rule->quiz_correct_answer === null ? null : (int) $rule->quiz_correct_answer,
            'is_group_only' => filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN),
            'is_active' => filter_var($rule->is_active, FILTER_VALIDATE_BOOLEAN),
            'sort_order' => (int) $rule->sort_order, 'version' => (int) $rule->version,
        ];
    }

    private function validateRulePhrase(array $rule): void
    {
        if ($rule['is_active'] && ! $rule['is_group_only'] && ! $this->hasQuiz($rule) && trim($rule['confirmation_phrase'] ?? '') === '') {
            throw ValidationException::withMessages([
                'confirmation_phrase' => __('validation.required', ['attribute' => isset($rule['id']) ? 'rules.'.$rule['id'].'.confirmation_phrase' : 'confirmation_phrase']),
            ]);
        }
    }

    private function hasQuiz(array $rule): bool
    {
        return is_string($rule['quiz_question'] ?? null)
            && trim($rule['quiz_question']) !== ''
            && is_array($rule['quiz_options'] ?? null)
            && count($rule['quiz_options']) >= 2
            && count($rule['quiz_options']) <= 4
            && is_int($rule['quiz_correct_answer'] ?? null)
            && array_key_exists($rule['quiz_correct_answer'], $rule['quiz_options']);
    }

    private function validateRuleQuiz(array $rule): void
    {
        $question = $rule['quiz_question'] ?? null;
        $options = $rule['quiz_options'] ?? null;
        $answer = $rule['quiz_correct_answer'] ?? null;
        if ($question === null && $options === null && $answer === null) {
            return;
        }

        if (! is_string($question) || trim($question) === '') {
            throw ValidationException::withMessages([
                'quiz_question' => __('A community rule quiz question is required.'),
            ]);
        }
        if (! is_array($options) || count($options) < 2 || count($options) > 4) {
            throw ValidationException::withMessages([
                'quiz_options' => __('A community rule quiz requires two to four answer options.'),
            ]);
        }
        if (! is_int($answer) || ! array_key_exists($answer, $options)) {
            throw ValidationException::withMessages([
                'quiz_correct_answer' => __('Select a correct answer from the available options.'),
            ]);
        }
    }
}
