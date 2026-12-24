<?php

namespace HiEvents\Repository\Interfaces;

use Illuminate\Support\Collection;

interface FerryRepositoryInterface
{
    public function lockEvent(int $eventId): void;

    public function piers(int $eventId): Collection;

    public function piersIncludingDeleted(int $eventId): Collection;

    public function pier(int $eventId, int $id, bool $lock = false): object;

    public function sailings(int $eventId): Collection;

    public function sailing(int $eventId, int $id, bool $lock = false): object;

    public function createPier(int $eventId, array $data): object;

    public function updatePier(int $eventId, int $id, array $data): object;

    public function deletePier(int $eventId, int $id): void;

    public function pierInUse(int $eventId, int $id): bool;

    public function createSailing(int $eventId, array $data): object;

    public function updateSailing(int $eventId, int $id, array $data): object;

    public function deleteSailing(int $eventId, int $id): void;

    public function sailingHasActiveBookings(int $eventId, int $id): bool;

    public function bookingCounts(int $eventId): Collection;

    public function timezone(int $eventId): string;
}
