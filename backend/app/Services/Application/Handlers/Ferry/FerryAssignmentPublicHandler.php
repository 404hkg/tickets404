<?php

namespace HiEvents\Services\Application\Handlers\Ferry;

use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\SelfService\SelfServiceValidationTrait;
use HiEvents\Services\Domain\Ferry\FerrySelfServiceChangeService;
use HiEvents\Services\Domain\Order\OrderOwnerAuthorizationService;
use Illuminate\Validation\ValidationException;

class FerryAssignmentPublicHandler
{
    use SelfServiceValidationTrait;

    public function __construct(
        private readonly EventRepositoryInterface $eventRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly FerrySelfServiceChangeService $changes,
        private readonly OrderOwnerAuthorizationService $ownerAuthorizationService,
    ) {}

    /**
     * @throws SelfServiceDisabledException
     */
    public function assignments(int $eventId, string $orderShortId, ?string $ownerAccessToken): array
    {
        $this->loadAndValidateEvent($eventId);
        $order = $this->loadAndValidateOrder($orderShortId, $eventId);
        $this->ownerAuthorizationService->authorize($order, $ownerAccessToken);

        return $this->changes->assignments($eventId, $orderShortId);
    }

    /**
     * @param  array<int, array{attendee_short_id: string, sailing_id: int}>  $assignments
     *
     * @throws SelfServiceDisabledException
     * @throws ValidationException
     */
    public function reassign(int $eventId, string $orderShortId, array $assignments, ?string $ownerAccessToken): array
    {
        $this->loadAndValidateEvent($eventId);
        $order = $this->loadAndValidateOrder($orderShortId, $eventId);
        $this->ownerAuthorizationService->authorize($order, $ownerAccessToken);

        return $this->changes->reassign($eventId, $orderShortId, $assignments);
    }
}
