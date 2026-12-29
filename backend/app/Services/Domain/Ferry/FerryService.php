<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;
use HiEvents\Repository\Interfaces\FerryRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FerryService
{
    public function __construct(
        private readonly FerryRepositoryInterface $repository,
        private readonly FerrySailingChangeNotificationService $sailingChangeNotificationService,
        private readonly FerryWaitlistService $waitlist,
    ) {}

    public function piers(int $eventId): array
    {
        return $this->repository->piers($eventId)->map(fn ($pier) => $this->pierData($pier))->all();
    }

    public function pier(int $eventId, int $pierId): array
    {
        return $this->pierData($this->repository->pier($eventId, $pierId));
    }

    public function savePier(int $eventId, array $data, ?int $pierId = null): array
    {
        return DB::transaction(function () use ($eventId, $pierId, $data) {
            $this->repository->lockEvent($eventId);
            $pier = $pierId === null
                ? $this->repository->createPier($eventId, $data)
                : $this->repository->updatePier($eventId, $pierId, $data);

            return $this->pierData($pier);
        });
    }

    public function deletePier(int $eventId, int $pierId): void
    {
        DB::transaction(function () use ($eventId, $pierId) {
            $this->repository->lockEvent($eventId);
            $this->repository->pier($eventId, $pierId, true);
            if ($this->repository->pierInUse($eventId, $pierId)) {
                throw ValidationException::withMessages(['pier_id' => __('validation.prohibited', ['attribute' => 'pier'])]);
            }
            $this->repository->deletePier($eventId, $pierId);
        });
    }

    public function reorder(int $eventId, array $data): void
    {
        DB::transaction(function () use ($eventId, $data) {
            $this->repository->lockEvent($eventId);
            $ids = array_map('intval', $data['pier_ids']);
            $existing = $this->repository->piers($eventId)->pluck('id')->map(fn ($id) => (int) $id)->all();
            sort($existing);
            $sorted = $ids;
            sort($sorted);
            if ($existing !== $sorted) {
                throw ValidationException::withMessages(['pier_ids' => __('validation.exists', ['attribute' => 'pier_ids'])]);
            }
            foreach ($ids as $position => $id) {
                $this->repository->updatePier($eventId, $id, ['sort_order' => $position]);
            }
        });
    }

    public function sailings(int $eventId): array
    {
        $sailings = $this->repository->sailings($eventId);
        $piers = $this->repository->piersIncludingDeleted($eventId)->keyBy('id');
        $timezone = $this->repository->timezone($eventId);
        $counts = $this->repository->bookingCounts($eventId);

        return $sailings->map(function ($sailing) use ($eventId, $piers, $timezone, $counts) {
            $capacity = $this->waitlist->capacitySnapshot($eventId, (int) $sailing->id);

            return $this->sailingData(
                $sailing,
                $piers->get($sailing->departure_pier_id),
                $timezone,
                (int) $counts->get($sailing->id, 0),
                $capacity,
            );
        })->all();
    }

    public function grouped(int $eventId): array
    {
        $grouped = ['OUTBOUND' => [], 'RETURN' => []];
        foreach ($this->sailings($eventId) as $sailing) {
            $grouped[$sailing['direction']][] = $sailing;
        }

        return $grouped;
    }

    public function sailing(int $eventId, int $sailingId): array
    {
        $sailing = $this->repository->sailing($eventId, $sailingId);
        $pier = $this->repository->piersIncludingDeleted($eventId)->firstWhere('id', $sailing->departure_pier_id);

        return $this->sailingData(
            $sailing,
            $pier,
            $this->repository->timezone($eventId),
            (int) $this->repository->bookingCounts($eventId)->get($sailingId, 0),
            $this->waitlist->capacitySnapshot($eventId, $sailingId),
        );
    }

    public function saveSailing(
        int $eventId,
        array $data,
        ?int $sailingId = null,
        bool $notifyGuests = false,
        ?string $changeNote = null,
    ): array {
        $timezone = $this->repository->timezone($eventId);
        foreach (['departs_at', 'arrives_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field], $timezone)->setTimezone($timezone)->format('Y-m-d H:i:s');
            }
        }

        return DB::transaction(function () use ($eventId, $sailingId, $data, $timezone, $notifyGuests, $changeNote) {
            $this->repository->lockEvent($eventId);
            try {
                $pier = $this->repository->pier($eventId, (int) $data['departure_pier_id'], true);
            } catch (HttpException $exception) {
                throw ValidationException::withMessages([
                    'departure_pier_id' => __('validation.exists', [
                        'attribute' => $data['direction'] === 'OUTBOUND' ? __('Departure pier') : __('Arrival pier'),
                    ]),
                ]);
            }
            $previous = $sailingId === null ? null : $this->repository->sailing($eventId, $sailingId, true);
            $counts = $this->repository->bookingCounts($eventId);
            $capacity = $sailingId === null ? null : $this->waitlist->capacitySnapshot($eventId, $sailingId);
            $booked = $sailingId === null ? 0 : $capacity['active_booked_seats'];
            $bookable = (int) $data['capacity'] - (int) $data['staff_hold'];
            $committedSeats = $booked + ($capacity['active_waitlist_holds'] ?? 0);
            if ($bookable < $committedSeats) {
                throw ValidationException::withMessages([
                    'capacity' => __('This sailing already has :booked booked seats. Capacity minus staff hold must be at least :booked (currently :bookable). Move guests first or adjust capacity or staff hold.', [
                        'booked' => $committedSeats,
                        'bookable' => $bookable,
                    ]),
                ]);
            }
            $previousPier = $previous === null
                ? null
                : $this->repository->piersIncludingDeleted($eventId)->firstWhere('id', $previous->departure_pier_id);
            $sailing = $sailingId === null
                ? $this->repository->createSailing($eventId, $data)
                : $this->repository->updateSailing($eventId, $sailingId, $data);
            $pier = $this->repository->piersIncludingDeleted($eventId)->firstWhere('id', $sailing->departure_pier_id);
            $this->waitlist->processAvailableSeats($eventId, (int) $sailing->id);

            if ($notifyGuests && $previous !== null && $this->scheduleChanged($previous, $sailing)
            ) {
                $this->sailingChangeNotificationService->queueAfterCommit(
                    eventId: $eventId,
                    sailingId: $sailingId,
                    oldSailing: $this->sailingSnapshot($previous, $previousPier, $timezone),
                    newSailing: $this->sailingSnapshot($sailing, $pier, $timezone),
                    changeNote: $changeNote,
                );
            }

            return $this->sailingData(
                $sailing,
                $pier,
                $timezone,
                $booked,
                $this->waitlist->capacitySnapshot($eventId, (int) $sailing->id),
            );
        });
    }

    public function deleteSailing(int $eventId, int $sailingId): void
    {
        DB::transaction(function () use ($eventId, $sailingId) {
            $this->repository->lockEvent($eventId);
            $this->repository->sailing($eventId, $sailingId, true);
            if ($this->repository->sailingHasActiveBookings($eventId, $sailingId)) {
                throw ValidationException::withMessages([
                    'sailing_id' => __('A sailing with active bookings cannot be deleted.'),
                ]);
            }
            $this->repository->deleteSailing($eventId, $sailingId);
        });
    }

    public function copy(int $sourceId, int $targetId, int $days): void
    {
        DB::transaction(function () use ($sourceId, $targetId, $days) {
            $ids = [$sourceId, $targetId];
            sort($ids);
            foreach ($ids as $id) {
                $this->repository->lockEvent($id);
            }
            $pierMap = [];
            foreach ($this->repository->piers($sourceId) as $pier) {
                $data = $this->pierData($pier);
                unset($data['id']);
                $pierMap[$pier->id] = $this->repository->createPier($targetId, $data)->id;
            }
            foreach ($this->repository->sailings($sourceId) as $sailing) {
                $data = (array) $sailing;
                unset($data['id'], $data['event_id'], $data['created_at'], $data['updated_at'], $data['deleted_at']);
                if (! isset($pierMap[$sailing->departure_pier_id])) {
                    throw ValidationException::withMessages(['source_event_id' => __('validation.exists', ['attribute' => 'departure_pier_id'])]);
                }
                $data['departure_pier_id'] = $pierMap[$sailing->departure_pier_id];
                foreach (['departs_at', 'arrives_at'] as $field) {
                    if ($data[$field] !== null) {
                        $data[$field] = $this->shiftDate($data[$field], $days);
                    }
                }
                $this->repository->createSailing($targetId, $data);
            }
        });
    }

    public function shiftDate(string $date, int $days): string
    {
        return Carbon::parse($date)->addDays($days)->format('Y-m-d H:i:s');
    }

    private function pierData(object $pier): array
    {
        return [
            'id' => (int) $pier->id, 'name' => $pier->name, 'short_description' => $pier->short_description,
            'colour' => $pier->colour, 'symbol' => $pier->symbol, 'sort_order' => (int) $pier->sort_order, 'is_tbc' => filter_var($pier->is_tbc, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function scheduleChanged(object $previous, object $updated): bool
    {
        foreach (['direction', 'departs_at', 'arrives_at', 'departure_pier_id', 'arrival_label', 'boat_name'] as $field) {
            $oldValue = $previous->{$field} ?? null;
            $newValue = $updated->{$field} ?? null;
            if ($field === 'departure_pier_id') {
                $oldValue = (int) $oldValue;
                $newValue = (int) $newValue;
            }

            if ($oldValue !== $newValue) {
                return true;
            }
        }

        return false;
    }

    private function sailingSnapshot(object $sailing, object $pier, string $timezone): array
    {
        return [
            'direction' => $sailing->direction,
            'departs_at' => Carbon::parse($sailing->departs_at, $timezone)->setTimezone($timezone)->toIso8601String(),
            'arrives_at' => $sailing->arrives_at === null
                ? null
                : Carbon::parse($sailing->arrives_at, $timezone)->setTimezone($timezone)->toIso8601String(),
            'departure_pier' => [
                'name' => $pier->name,
                'symbol' => $pier->symbol,
                'colour' => $pier->colour,
                'is_tbc' => filter_var($pier->is_tbc, FILTER_VALIDATE_BOOLEAN),
            ],
            'arrival_label' => $sailing->arrival_label,
            'boat_name' => $sailing->boat_name,
        ];
    }

    private function sailingData(object $sailing, object $pier, string $timezone, int $booked, array $capacity): array
    {
        return [
            'id' => (int) $sailing->id, 'direction' => $sailing->direction,
            'departs_at' => Carbon::parse($sailing->departs_at, $timezone)->toIso8601String(),
            'arrives_at' => $sailing->arrives_at ? Carbon::parse($sailing->arrives_at, $timezone)->toIso8601String() : null,
            'departure_pier_id' => (int) $sailing->departure_pier_id, 'departure_pier' => $this->pierData($pier),
            'arrival_label' => $sailing->arrival_label, 'boat_name' => $sailing->boat_name,
            'capacity' => (int) $sailing->capacity, 'staff_hold' => (int) $sailing->staff_hold,
            'seats_available' => (int) $sailing->capacity - (int) $sailing->staff_hold,
            'bookable_capacity' => $capacity['bookable_capacity'],
            'booked_count' => $booked,
            'waitlist_hold' => $capacity['active_waitlist_holds'],
            'waitlist_count' => $this->waitlist->waitingCount((int) $sailing->id),
            'remaining_seats' => $capacity['public_available'],
            'description' => $sailing->description, 'price' => (float) $sailing->price,
            'is_hidden' => filter_var($sailing->is_hidden, FILTER_VALIDATE_BOOLEAN), 'sort_order' => (int) $sailing->sort_order,
        ];
    }
}
