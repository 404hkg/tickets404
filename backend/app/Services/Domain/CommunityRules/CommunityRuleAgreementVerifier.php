<?php

namespace HiEvents\Services\Domain\CommunityRules;

use Illuminate\Support\Collection;

class CommunityRuleAgreementVerifier
{
    public function matches(
        object $settings,
        Collection $rules,
        array $agreedRuleIds,
        ?string $phrase,
        array $rulePhrases,
        array $quizAnswers = [],
    ): bool {
        $requiredIds = $rules->pluck('id')->map(fn ($id) => (int) $id)->all();
        $agreedIds = array_values(array_unique(array_map('intval', $agreedRuleIds)));
        sort($requiredIds);
        sort($agreedIds);

        if ($requiredIds !== $agreedIds) {
            return false;
        }

        if (($settings->phrase_mode ?? 'SINGLE') !== 'PER_RULE' && ! $this->matchesPhrase($settings->confirmation_phrase, $phrase)) {
            return false;
        }

        foreach ($rules as $rule) {
            $options = $rule->quiz_options ?? null;
            if (is_string($options)) {
                $options = json_decode($options, true);
            }
            if (is_array($options) && count($options) >= 2) {
                if (
                    ! array_key_exists($rule->id, $quizAnswers)
                    || (int) $quizAnswers[$rule->id] !== (int) $rule->quiz_correct_answer
                ) {
                    return false;
                }

                continue;
            }
            $expected = $rule->confirmation_phrase;
            if (($settings->phrase_mode ?? 'SINGLE') !== 'PER_RULE') {
                continue;
            }
            if (filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN) || ! is_string($expected) || trim($expected) === '') {
                continue;
            }
            if (! $this->matchesPhrase($expected, $rulePhrases[$rule->id] ?? null)) {
                return false;
            }
        }

        return $this->hasExactlyQuizAnswers($rules, $quizAnswers);
    }

    private function hasExactlyQuizAnswers(Collection $rules, array $quizAnswers): bool
    {
        $quizRuleIds = $rules->filter(function (object $rule) {
            $options = $rule->quiz_options ?? null;
            if (is_string($options)) {
                $options = json_decode($options, true);
            }

            return is_array($options) && count($options) >= 2;
        })->pluck('id')->map(fn ($id) => (int) $id)->all();
        $answerRuleIds = array_map('intval', array_keys($quizAnswers));
        sort($quizRuleIds);
        sort($answerRuleIds);

        return $quizRuleIds === $answerRuleIds;
    }

    private function matchesPhrase(string $expected, mixed $actual): bool
    {
        return is_string($actual) && mb_strtolower(trim($actual)) === mb_strtolower(trim($expected));
    }
}
