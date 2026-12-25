<?php

namespace HiEvents\Services\Domain\CommunityRules;

use Illuminate\Support\Collection;

class CommunityRuleAgreementVerifier
{
    public function matches(object $settings, Collection $rules, array $agreedRuleIds, ?string $phrase, array $rulePhrases): bool
    {
        $requiredIds = $rules->pluck('id')->map(fn ($id) => (int) $id)->all();
        $agreedIds = array_values(array_unique(array_map('intval', $agreedRuleIds)));
        sort($requiredIds);
        sort($agreedIds);

        if ($requiredIds !== $agreedIds) {
            return false;
        }

        if (($settings->phrase_mode ?? 'SINGLE') !== 'PER_RULE') {
            return $this->matchesPhrase($settings->confirmation_phrase, $phrase);
        }

        foreach ($rules as $rule) {
            $expected = $rule->confirmation_phrase;
            if (filter_var($rule->is_group_only, FILTER_VALIDATE_BOOLEAN) || ! is_string($expected) || trim($expected) === '') {
                continue;
            }
            if (! $this->matchesPhrase($expected, $rulePhrases[$rule->id] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function matchesPhrase(string $expected, mixed $actual): bool
    {
        return is_string($actual) && mb_strtolower(trim($actual)) === mb_strtolower(trim($expected));
    }
}
