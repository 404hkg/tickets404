<?php

namespace HiEvents\Services\Application\Handlers\Ferry;

use HiEvents\DomainObjects\Enums\FerryDirection;
use HiEvents\DomainObjects\Enums\FerryPierSymbol;
use HiEvents\Services\Domain\Ferry\FerryService;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FerryHandler
{
    public function __construct(
        private readonly FerryService $service,
        private readonly ProvisionalFerrySailingService $provisionalSailings,
    ) {}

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
        if (array_key_exists('min_passengers', $input)
            && ($input['min_passengers'] === '' || $input['min_passengers'] === 0 || $input['min_passengers'] === '0')) {
            $input['min_passengers'] = null;
        }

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
            'min_passengers' => ['nullable', 'integer', 'min:0', 'lte:capacity'],
            'confirmation_deadline_at' => ['nullable', 'date'],
            'include_processing_fee_on_refund' => ['sometimes', 'boolean'],
            'refund_window_hours' => ['nullable', 'integer', 'between:1,720'],
            'change_cutoff_hours' => ['sometimes', 'nullable', 'integer', 'between:0,720'],
            'manifest_locked' => ['sometimes', 'boolean'],
        ])->validate();

        if (($data['min_passengers'] ?? null) !== null && (int) $data['min_passengers'] === 0) {
            $data['min_passengers'] = null;
        }

        if (($data['min_passengers'] ?? null) !== null && empty($data['confirmation_deadline_at'])) {
            throw ValidationException::withMessages([
                'confirmation_deadline_at' => __('A confirmation deadline is required when a passenger minimum is set.'),
            ]);
        }
        if (($data['min_passengers'] ?? null) !== null
            && Carbon::parse($data['confirmation_deadline_at'])->greaterThanOrEqualTo(Carbon::parse($data['departs_at']))) {
            throw ValidationException::withMessages([
                'confirmation_deadline_at' => __('The confirmation deadline must be before departure.'),
            ]);
        }
        if (($data['min_passengers'] ?? null) !== null
            && (int) $data['min_passengers'] > (int) $data['capacity'] - (int) $data['staff_hold']) {
            throw ValidationException::withMessages([
                'min_passengers' => __('The passenger minimum cannot exceed the sailing capacity after staff hold.'),
            ]);
        }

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

    public function confirmSailing(int $eventId, int $sailingId): void
    {
        $this->provisionalSailings->confirmIfReady($eventId, $sailingId, override: true);
    }

    public function cancelSailing(int $eventId, int $sailingId): void
    {
        $this->provisionalSailings->cancel($eventId, $sailingId);
    }

    public function refundWindow(int $eventId): int
    {
        return $this->service->refundWindowHours($eventId);
    }

    public function saveRefundWindow(int $eventId, array $input): array
    {
        $data = Validator::make($input, [
            'refund_window_hours' => ['required_without:ferry_change_cutoff_hours', 'integer', 'between:1,720'],
            'ferry_change_cutoff_hours' => ['required_without:refund_window_hours', 'integer', 'between:0,720'],
        ])->validate();

        return $this->service->saveFerrySettings($eventId, $data);
    }

    public function changeCutoff(int $eventId): int
    {
        return $this->service->changeCutoffHours($eventId);
    }

    public function copy(int $sourceId, int $targetId, int $days): void
    {
        $this->service->copy($sourceId, $targetId, $days);
    }
}
