<?php

namespace HiEvents\Services\Application\Handlers\SelfService;

use HiEvents\DomainObjects\Generated\AttendeeDomainObjectAbstract;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\SelfService\DTO\EditAttendeePublicDTO;
use HiEvents\Services\Domain\Ferry\FerryDeparture;
use HiEvents\Services\Domain\Order\OrderOwnerAuthorizationService;
use HiEvents\Services\Domain\SelfService\DTO\EditAttendeeResultDTO;
use HiEvents\Services\Domain\SelfService\SelfServiceEditAttendeeService;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class EditAttendeePublicHandler
{
    use SelfServiceValidationTrait;

    public function __construct(
        private readonly AttendeeRepositoryInterface $attendeeRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly SelfServiceEditAttendeeService $selfServiceEditAttendeeService,
        private readonly FerryBookingRepository $ferryBookingRepository,
        private readonly OrderOwnerAuthorizationService $ownerAuthorizationService,
    ) {}

    /**
     * @throws SelfServiceDisabledException
     * @throws ResourceConflictException
     */
    public function handle(EditAttendeePublicDTO $dto): EditAttendeeResultDTO
    {
        $this->loadAndValidateEvent($dto->eventId);
        $order = $this->loadAndValidateOrder($dto->orderShortId, $dto->eventId);
        $this->ownerAuthorizationService->authorize($order, $dto->ownerAccessToken);

        $attendee = $this->attendeeRepository->findFirstWhere([
            AttendeeDomainObjectAbstract::SHORT_ID => $dto->attendeeShortId,
            AttendeeDomainObjectAbstract::ORDER_ID => $order->getId(),
            AttendeeDomainObjectAbstract::EVENT_ID => $dto->eventId,
        ]);

        if (! $attendee) {
            throw new ResourceNotFoundException(__('Attendee not found'));
        }

        $isClosedToChanges = $this->ferryBookingRepository
            ->attendeeSailings($dto->eventId, $attendee->getId())
            ->contains(fn (object $sailing) => FerryDeparture::isClosedToChanges($sailing, $sailing));

        if ($isClosedToChanges) {
            throw new ResourceConflictException(__('Guest details can no longer be changed because the ferry change cutoff has passed.'));
        }

        return $this->selfServiceEditAttendeeService->editAttendee(
            attendee: $attendee,
            firstName: $dto->firstName,
            lastName: $dto->lastName,
            email: $dto->email,
            ipAddress: $dto->ipAddress,
            userAgent: $dto->userAgent
        );
    }
}
