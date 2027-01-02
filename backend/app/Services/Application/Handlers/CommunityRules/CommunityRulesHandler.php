<?php

namespace HiEvents\Services\Application\Handlers\CommunityRules;

use HiEvents\Services\Domain\CommunityRules\CommunityRulesService;
use HiEvents\Services\Infrastructure\HtmlPurifier\HtmlPurifierService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidationValidator;

class CommunityRulesHandler
{
    public function __construct(
        private readonly CommunityRulesService $service,
        private readonly HtmlPurifierService $purifier,
    ) {}

    public function get(int $eventId): array
    {
        return $this->service->get($eventId);
    }

    public function saveSettings(int $eventId, array $input): array
    {
        $data = Validator::make($input, [
            'is_enabled' => ['required', 'boolean'],
            'confirmation_phrase' => ['required', 'string', 'max:120'],
            'phrase_mode' => ['sometimes', 'string', 'in:SINGLE,PER_RULE'],
        ])->validate();

        return $this->service->saveSettings($eventId, $data);
    }

    public function saveRule(int $eventId, array $input, ?int $ruleId = null): array
    {
        if (isset($input['confirmation_phrase']) && is_string($input['confirmation_phrase'])) {
            $input['confirmation_phrase'] = trim($input['confirmation_phrase']);
        }
        if (isset($input['quiz_question']) && is_string($input['quiz_question'])) {
            $input['quiz_question'] = trim($input['quiz_question']);
        }
        if (isset($input['quiz_options']) && is_array($input['quiz_options'])) {
            $input['quiz_options'] = array_map(
                fn ($option) => is_string($option) ? trim($option) : $option,
                $input['quiz_options'],
            );
        }
        $data = Validator::make($input, [
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string'],
            'short_reminder' => ['required', 'string', 'max:160'],
            'is_group_only' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'confirmation_phrase' => ['sometimes', 'nullable', 'string', 'max:120'],
            'quiz_question' => ['sometimes', 'nullable', 'string', 'max:500'],
            'quiz_options' => ['sometimes', 'nullable', 'array', 'min:2', 'max:4'],
            'quiz_options.*' => ['required', 'string', 'max:120'],
            'quiz_correct_answer' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3'],
        ])->validate();
        if (array_key_exists('quiz_correct_answer', $data) && $data['quiz_correct_answer'] !== null) {
            $data['quiz_correct_answer'] = (int) $data['quiz_correct_answer'];
        }
        $this->validateQuizOptions($data);
        $data['body'] = $this->purifier->purify($data['body']);
        if (trim(html_entity_decode(strip_tags($data['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\xC2\xA0") === '') {
            throw ValidationException::withMessages(['body' => __('validation.required', ['attribute' => 'body'])]);
        }

        return $this->service->saveRule($eventId, $data, $ruleId);
    }

    private function validateQuizOptions(array $data): void
    {
        $options = $data['quiz_options'] ?? null;
        if (! is_array($options)) {
            return;
        }

        $normalized = array_map(fn (string $option) => mb_strtolower($option), $options);
        if (count(array_unique($normalized)) !== count($normalized)) {
            throw ValidationException::withMessages([
                'quiz_options' => __('Community rule quiz options must be unique.'),
            ]);
        }
    }

    public function deleteRule(int $eventId, int $ruleId): void
    {
        $this->service->deleteRule($eventId, $ruleId);
    }

    public function reorder(int $eventId, array $input): void
    {
        $validator = Validator::make($input, [
            'rule_ids' => ['present', 'array'],
            'rule_ids.*' => ['required', 'integer', 'min:1'],
        ]);
        $validator->after(function (ValidationValidator $validator) use ($input) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $ids = $input['rule_ids'] ?? null;
            if (is_array($ids) && count(array_unique(array_map('intval', $ids))) !== count($ids)) {
                $validator->errors()->add('rule_ids', __('validation.distinct', ['attribute' => 'rule_ids']));
            }
        });
        $this->service->reorder($eventId, $validator->validate()['rule_ids']);
    }

    public function copy(int $sourceId, int $targetId): void
    {
        $this->service->copy($sourceId, $targetId);
    }
}
