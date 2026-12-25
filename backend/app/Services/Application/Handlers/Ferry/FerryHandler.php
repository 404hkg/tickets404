<?php

namespace HiEvents\Services\Application\Handlers\Ferry;

use HiEvents\DomainObjects\Enums\FerryDirection;
use HiEvents\DomainObjects\Enums\FerryPierSymbol;
use HiEvents\Services\Domain\Ferry\FerryService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class FerryHandler
{
    public function __construct(private readonly FerryService $service) {}

    public function piers(int $eventId): array
    {
        return $this->service->piers($eventId);
    }

    public function pier(int $eventId, int $pierId): array
    {
        return $this->service->pier($eventId, $pierId);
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

        return $this->service->savePier($eventId, $data, $pierId);
    }

    public function deletePier(int $eventId, int $pierId): void
    {
        $this->service->deletePier($eventId, $pierId);
    }

    public function reorder(int $eventId, array $input): void
    {
        $data = Validator::make($input, [
            'pier_ids' => ['required', 'array'],
            'pier_ids.*' => ['required', 'integer'],
        ])->validate();
        $this->service->reorder($eventId, $data);
    }

    public function sailings(int $eventId): array
    {
        return $this->service->sailings($eventId);
    }

    public function grouped(int $eventId): array
    {
        return $this->service->grouped($eventId);
    }

    public function sailing(int $eventId, int $sailingId): array
    {
        return $this->service->sailing($eventId, $sailingId);
    }

    public function saveSailing(int $eventId, array $input, ?int $sailingId = null): array
    {
        $data = Validator::make($input, [
            'direction' => ['required', Rule::enum(FerryDirection::class)],
            'departs_at' => ['required', 'date'],
            'arrives_at' => ['nullable', 'date', 'after_or_equal:departs_at'],
            'departure_pier_id' => ['required', 'integer'],
            'arrival_label' => ['nullable', 'string'],
            'boat_name' => ['nullable', 'string', 'max:255'],
            'capacity' => ['required', 'integer', 'between:1,500'],
            'staff_hold' => ['required', 'integer', 'min:0', 'lte:capacity'],
            'description' => ['nullable', 'string'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'is_hidden' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'notify_guests' => ['sometimes', 'boolean'],
            'change_note' => ['nullable', 'string', 'max:500'],
        ])->validate();

        if (array_key_exists('arrival_label', $data)) {
            $label = trim($data['arrival_label'] ?? '');
            $data['arrival_label'] = $label === '' ? null : $label;
        }

        $notifyGuests = (bool) ($data['notify_guests'] ?? false);
        $changeNote = isset($data['change_note']) ? trim($data['change_note']) : null;
        unset($data['notify_guests'], $data['change_note']);

        return $this->service->saveSailing($eventId, $data, $sailingId, $notifyGuests, $changeNote);
    }

    public function deleteSailing(int $eventId, int $sailingId): void
    {
        $this->service->deleteSailing($eventId, $sailingId);
    }

    public function copy(int $sourceId, int $targetId, int $days): void
    {
        $this->service->copy($sourceId, $targetId, $days);
    }
}
