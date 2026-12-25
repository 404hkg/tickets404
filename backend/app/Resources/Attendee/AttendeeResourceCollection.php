<?php

namespace HiEvents\Resources\Attendee;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;

class AttendeeResourceCollection extends ResourceCollection
{
    private string $resourceClass;

    private ?bool $includeOnlineConnectionDetails;

    public function __construct(
        mixed $resource,
        string $resourceClass,
        ?bool $includeOnlineConnectionDetails = null,
    ) {
        $this->resourceClass = $resourceClass;
        $this->includeOnlineConnectionDetails = $includeOnlineConnectionDetails;
        $this->collects = $resourceClass;

        $attendees = $this->attendeesFrom($resource);
        $this->resource = $resource;

        $ticketDetails = [];
        foreach ($attendees->groupBy(fn (AttendeeDomainObject $attendee) => $attendee->getEventId()) as $eventId => $eventAttendees) {
            $service = app(FerryTicketDetailsService::class);
            $ferryBookings = $service->forAttendees(
                (int) $eventId,
                $eventAttendees->map(fn (AttendeeDomainObject $attendee) => $attendee->getId())->all(),
            );
            $reminders = $service->communityRuleReminders((int) $eventId);
            foreach ($eventAttendees as $attendee) {
                $ticketDetails[$attendee->getId()] = [
                    'ferryBookings' => $ferryBookings[$attendee->getId()] ?? [],
                    'communityRuleReminders' => $reminders,
                ];
            }
        }

        $this->collection = $attendees->map(function (AttendeeDomainObject $attendee) use ($ticketDetails) {
            $details = $ticketDetails[$attendee->getId()] ?? [];

            if ($this->resourceClass === AttendeeResourcePublic::class) {
                return new AttendeeResourcePublic(
                    $attendee,
                    $this->includeOnlineConnectionDetails,
                    $details['ferryBookings'] ?? [],
                    $details['communityRuleReminders'] ?? [],
                );
            }

            return new AttendeeResource(
                $attendee,
                $details['ferryBookings'] ?? [],
                $details['communityRuleReminders'] ?? [],
            );
        });

        if ($this->resource instanceof AbstractPaginator) {
            $this->resource->setCollection($this->collection);
        }
    }

    private function attendeesFrom(mixed $resource): Collection
    {
        $items = $resource instanceof AbstractPaginator
            ? $resource->getCollection()
            : collect($resource);

        return $items
            ->map(fn ($item) => $item instanceof JsonResource ? $item->resource : $item)
            ->filter(fn ($item) => $item instanceof AttendeeDomainObject)
            ->values();
    }
}
