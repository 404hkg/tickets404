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
}
