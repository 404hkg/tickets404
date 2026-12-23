<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;
use HiEvents\DomainObjects\Enums\FerryDirection;
use HiEvents\DomainObjects\Enums\FerryPierSymbol;
use HiEvents\Repository\FerryRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FerryService
{
    public function __construct(private readonly FerryRepository $repository) {}

    public function piers(int $eventId): array
    {
        return $this->repository->piers($eventId)->map(fn ($pier) => $this->pierData($pier))->all();
    }

    public function pier(int $eventId, int $pierId): array
    {
        return $this->pierData($this->repository->pier($eventId, $pierId));
    }

    public function savePier(int $eventId, array $input, ?int $pierId = null): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:255'],
            'colour' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'symbol' => ['required', Rule::enum(FerryPierSymbol::class)],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_tbc' => ['sometimes', 'boolean'],
        ])->validate();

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

    public function reorder(int $eventId, array $input): void
    {
        $data = Validator::make($input, ['pier_ids' => ['required', 'array'], 'pier_ids.*' => ['required', 'integer']])->validate();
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

        return $sailings->map(fn ($sailing) => $this->sailingData($sailing, $piers->get($sailing->departure_pier_id), $timezone))->all();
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

        return $this->sailingData($sailing, $pier, $this->repository->timezone($eventId));
    }

    public function saveSailing(int $eventId, array $input, ?int $sailingId = null): array
    {
        $data = Validator::make($input, [
            'direction' => ['required', Rule::enum(FerryDirection::class)],
            'departs_at' => ['required', 'date'],
            'arrives_at' => ['nullable', 'date', 'after_or_equal:departs_at'],
            'departure_pier_id' => ['required', 'integer'],
            'arrival_label' => ['required', 'string'],
            'boat_name' => ['nullable', 'string', 'max:255'],
            'capacity' => ['required', 'integer', 'between:1,500'],
            'staff_hold' => ['required', 'integer', 'min:0', 'lte:capacity'],
            'description' => ['nullable', 'string'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'is_hidden' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ])->validate();
        $timezone = $this->repository->timezone($eventId);
        foreach (['departs_at', 'arrives_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field], $timezone)->setTimezone($timezone)->format('Y-m-d H:i:s');
            }
        }

        return DB::transaction(function () use ($eventId, $sailingId, $data, $timezone) {
            $this->repository->lockEvent($eventId);
            try {
                $pier = $this->repository->pier($eventId, (int) $data['departure_pier_id'], true);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                throw ValidationException::withMessages(['departure_pier_id' => __('validation.exists', ['attribute' => 'departure_pier_id'])]);
            }
            $sailing = $sailingId === null
                ? $this->repository->createSailing($eventId, $data)
                : $this->repository->updateSailing($eventId, $sailingId, $data);

            return $this->sailingData($sailing, $pier, $timezone);
        });
    }

    public function deleteSailing(int $eventId, int $sailingId): void
    {
        DB::transaction(function () use ($eventId, $sailingId) {
            $this->repository->lockEvent($eventId);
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

    private function sailingData(object $sailing, object $pier, string $timezone): array
    {
        return [
            'id' => (int) $sailing->id, 'direction' => $sailing->direction,
            'departs_at' => Carbon::parse($sailing->departs_at, $timezone)->toIso8601String(),
            'arrives_at' => $sailing->arrives_at ? Carbon::parse($sailing->arrives_at, $timezone)->toIso8601String() : null,
            'departure_pier_id' => (int) $sailing->departure_pier_id, 'departure_pier' => $this->pierData($pier),
            'arrival_label' => $sailing->arrival_label, 'boat_name' => $sailing->boat_name,
            'capacity' => (int) $sailing->capacity, 'staff_hold' => (int) $sailing->staff_hold,
            'seats_available' => (int) $sailing->capacity - (int) $sailing->staff_hold,
            'description' => $sailing->description, 'price' => (float) $sailing->price,
            'is_hidden' => filter_var($sailing->is_hidden, FILTER_VALIDATE_BOOLEAN), 'sort_order' => (int) $sailing->sort_order,
        ];
    }
}
