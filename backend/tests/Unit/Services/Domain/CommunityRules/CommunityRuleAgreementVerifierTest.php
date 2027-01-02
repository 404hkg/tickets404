<?php

namespace Tests\Unit\Services\Domain\CommunityRules;

use HiEvents\Services\Domain\CommunityRules\CommunityRuleAgreementVerifier;
use Tests\TestCase;

class CommunityRuleAgreementVerifierTest extends TestCase
{
    public function test_per_rule_phrases_and_checkboxes_are_enforced(): void
    {
        $verifier = new CommunityRuleAgreementVerifier;
        $settings = (object) ['phrase_mode' => 'PER_RULE', 'confirmation_phrase' => 'Global'];
        $rules = collect([
            (object) ['id' => 1, 'is_group_only' => false, 'confirmation_phrase' => 'Respect Éveryone'],
            (object) ['id' => 2, 'is_group_only' => true, 'confirmation_phrase' => 'Ignored'],
            (object) ['id' => 3, 'is_group_only' => false, 'confirmation_phrase' => null],
            (object) ['id' => 4, 'is_group_only' => false, 'confirmation_phrase' => '  '],
        ]);

        $this->assertTrue($verifier->matches($settings, $rules, [1, 2, 3, 4, 1], null, [1 => '  respect éVERYONE ']));
        $this->assertFalse($verifier->matches($settings, $rules, [1, 2, 3], null, [1 => 'Respect Éveryone']));
        $this->assertFalse($verifier->matches($settings, $rules, [1, 2, 3, 4], null, []));
        $this->assertFalse($verifier->matches($settings, $rules, [1, 2, 3, 4], null, [1 => 'Wrong']));
        $this->assertFalse($verifier->matches($settings, $rules, [1, 2, 3, 4, 5], null, [1 => 'Respect Éveryone']));
    }

    public function test_single_mode_uses_the_global_phrase(): void
    {
        $verifier = new CommunityRuleAgreementVerifier;
        $settings = (object) ['confirmation_phrase' => 'I Agree'];
        $rules = collect([(object) ['id' => 1, 'is_group_only' => false, 'confirmation_phrase' => 'Other']]);

        $this->assertTrue($verifier->matches($settings, $rules, [1], ' i aGRee ', []));
        $this->assertFalse($verifier->matches($settings, $rules, [1], 'Other', [1 => 'Other']));
    }

    public function test_quiz_answers_replace_per_rule_phrases_and_are_checked_in_both_modes(): void
    {
        $verifier = new CommunityRuleAgreementVerifier;
        $rules = collect([
            (object) [
                'id' => 1,
                'is_group_only' => false,
                'confirmation_phrase' => null,
                'quiz_options' => ['Read the rules', 'Ignore the rules'],
                'quiz_correct_answer' => 0,
            ],
            (object) ['id' => 2, 'is_group_only' => false, 'confirmation_phrase' => 'Respect everyone'],
        ]);
        $perRuleSettings = (object) ['phrase_mode' => 'PER_RULE', 'confirmation_phrase' => 'Global'];

        $this->assertTrue($verifier->matches($perRuleSettings, $rules, [1, 2], null, [2 => 'Respect everyone'], [1 => 0]));
        $this->assertFalse($verifier->matches($perRuleSettings, $rules, [1, 2], null, [2 => 'Respect everyone'], [1 => 1]));
        $this->assertFalse($verifier->matches($perRuleSettings, $rules, [1, 2], null, [2 => 'Respect everyone'], []));
        $this->assertFalse($verifier->matches($perRuleSettings, $rules, [1, 2], null, [2 => 'Respect everyone'], [1 => 0, 2 => 0]));

        $singleSettings = (object) ['phrase_mode' => 'SINGLE', 'confirmation_phrase' => 'Global'];
        $this->assertTrue($verifier->matches($singleSettings, $rules, [1, 2], 'Global', [], [1 => 0]));
        $this->assertFalse($verifier->matches($singleSettings, $rules, [1, 2], 'wrong', [], [1 => 0]));
    }
}
