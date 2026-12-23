<?php

namespace HiEvents\Repository\Interfaces;

use Illuminate\Support\Collection;

interface CommunityRulesRepositoryInterface
{
    public function lockEvent(int $eventId): void;

    public function settings(int $eventId): ?object;

    public function saveSettings(int $eventId, array $data): object;

    public function rules(int $eventId): Collection;

    public function rule(int $eventId, int $ruleId): object;

    public function createRule(int $eventId, array $data): object;

    public function updateRule(int $eventId, int $ruleId, array $data): object;

    public function deleteRule(int $eventId, int $ruleId): void;

    public function deleteRules(int $eventId): void;
}
