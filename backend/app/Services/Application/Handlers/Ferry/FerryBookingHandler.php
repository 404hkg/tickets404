<?php

namespace HiEvents\Services\Application\Handlers\Ferry;

use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\FerryRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerrySailingChangeNotificationService;
use HiEvents\Services\Domain\Ferry\FerryService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FerryBookingHandler
{
    public function __construct(
        private readonly FerryBookingRepository $bookings,
        private readonly FerryRepositoryInterface $ferries,
        private readonly FerryService $service,
        private readonly FerrySailingChangeNotificationService $notifications,
        private readonly FerryWaitlistService $waitlist,
    ) {}

    /**
     * @return Collection<int, array{
     *   id: int,
     *   attendee_id: int,
     *   ferry_sailing_id: int,
     *   direction: string,
     *   created_at: string,
     *   attendee_name: string,
     *   email: string|null,
     *   order_short_id: string|null,
     *   order_status: string,
     *   booking_status: string,
     *   refund_if_not_running: bool,
     *   ticket_name: string|null,
     *   provisional_status: string|null,
     *   backup_sailing_id: int|null,
     *   pending_sailing: array{id: int, pier_name: string|null, departs_at: string}|null,
     *   can_edit_backup_choice: bool
     * }>
     */
    public function bookings(int $eventId, int $sailingId, array $input, bool $includeOrderReference): Collection
    {
        $data = Validator::make($input, ['search' => ['nullable', 'string', 'max:255']])->validate();
        $this->ferries->sailing($eventId, $sailingId);

        return $this->bookings->bookings($eventId, $sailingId, $data['search'] ?? null, $includeOrderReference);
    }

    public function sailing(int $eventId, int $sailingId): array
    {
        return $this->service->sailing($eventId, $sailingId);
    }

    public function move(int $eventId, int $bookingId, array $input, bool $includeOrderReference): array
    {
        $data = Validator::make($input, [
            'target_sailing_id' => ['required', 'integer', 'min:1'],
            'allow_overbook' => ['sometimes', 'boolean'],
            'notify_guest' => ['sometimes', 'boolean'],
        ])->validate();

        $targetId = (int) $data['target_sailing_id'];

        return DB::transaction(function () use ($eventId, $bookingId, $targetId, $data, $includeOrderReference) {
            $sourceId = $this->bookings->move($eventId, $bookingId, $targetId, filter_var($data['allow_overbook'] ?? false, FILTER_VALIDATE_BOOLEAN));
            if ($sourceId !== $targetId) {
                $this->waitlist->processAvailableSeats($eventId, $sourceId);
            }

            $source = $this->service->sailing($eventId, $sourceId);
            $target = $this->service->sailing($eventId, $targetId);
            if ($sourceId !== $targetId && filter_var($data['notify_guest'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $this->notifications->queueMovedGuestAfterCommit($eventId, $bookingId, $source, $target);
            }

            return [
                'booking' => $this->bookings->bookings($eventId, $targetId, null, $includeOrderReference, $bookingId)->first(),
                'source_sailing' => $source,
                'target_sailing' => $target,
            ];
        });
    }

    public function updateBackupChoice(int $eventId, int $bookingId, array $input): void
    {
        $data = Validator::make($input, [
            'backup_sailing_id' => ['present', 'nullable', 'integer', 'min:1'],
        ])->validate();

        $this->bookings->updateBackupChoice(
            $eventId,
            $bookingId,
            isset($data['backup_sailing_id']) ? (int) $data['backup_sailing_id'] : null,
        );
    }
}
