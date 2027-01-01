<?php

namespace HiEvents\Services\Application\Handlers\Ferry;

use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\SelfService\SelfServiceValidationTrait;
use HiEvents\Services\Domain\Ferry\FerrySelfServiceChangeService;
use Illuminate\Validation\ValidationException;

class FerryAssignmentPublicHandler
{
    use SelfServiceValidationTrait;

    public function __construct(
        private readonly EventRepositoryInterface $eventRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly FerrySelfServiceChangeService $changes,
    ) {}

    /**
     * @throws SelfServiceDisabledException
     */
    public function assignments(int $eventId, string $orderShortId): array
    {
        $this->loadAndValidateEvent($eventId);
        $this->loadAndValidateOrder($orderShortId, $eventId);

        return $this->changes->assignments($eventId, $orderShortId);
    }

    /**
     * @param  array<int, array{attendee_short_id: string, sailing_id: int}>  $assignments
     *
     * @throws SelfServiceDisabledException
     * @throws ValidationException
     */
    public function reassign(int $eventId, string $orderShortId, array $assignments): array
    {
        $this->loadAndValidateEvent($eventId);
        $this->loadAndValidateOrder($orderShortId, $eventId);

        return $this->changes->reassign($eventId, $orderShortId, $assignments);
    }
}
