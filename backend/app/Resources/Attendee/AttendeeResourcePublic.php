<?php

namespace HiEvents\Resources\Attendee;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\Resources\EventOccurrence\EventOccurrenceResourcePublic;
use HiEvents\Resources\Product\ProductMinimalResourcePublic;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AttendeeDomainObject
 */
class AttendeeResourcePublic extends JsonResource
{
    private readonly ?bool $includeOnlineConnectionDetails;

    private ?array $ferryBookings;

    private ?array $communityRuleReminders;

    public function __construct(
        $resource,
        ?bool $includeOnlineConnectionDetails = null,
        ?array $ferryBookings = null,
        ?array $communityRuleReminders = null,
    ) {
        parent::__construct($resource);
        $this->includeOnlineConnectionDetails = $includeOnlineConnectionDetails;
        $this->ferryBookings = $ferryBookings;
        $this->communityRuleReminders = $communityRuleReminders;
    }

    public static function collection($resource, ?bool $includeOnlineConnectionDetails = null): AttendeeResourceCollection
    {
        return new AttendeeResourceCollection($resource, self::class, $includeOnlineConnectionDetails);
    }

    public function toArray(Request $request): array
    {
        $includeOnlineConnectionDetails = $this->includeOnlineConnectionDetails
            ?? ($this->getStatus() === AttendeeStatus::ACTIVE->name);

        return [
            'id' => $this->getId(),
            'email' => $this->getEmail(),
            /** @var 'ACTIVE'|'AWAITING_PAYMENT'|'CANCELLED' */
            'status' => $this->getStatus(),
            'first_name' => $this->getFirstName(),
            'last_name' => $this->getLastName(),
            'public_id' => $this->getPublicId(),
            'short_id' => $this->getShortId(),
            'seat_uid' => $this->getSeatUid(),
            'seat_label' => $this->getSeatLabel(),
            /** @var array<int, array{direction: 'OUTBOUND'|'RETURN', sailing_id: int, price: float, departure_pier: array{name: string, symbol: ?string, colour: ?string, is_tbc: bool}, departs_at: string, arrives_at: ?string, arrival_label: ?string, boat_name: ?string}> */
            'ferry_bookings' => $this->ferryBookings ?? app(FerryTicketDetailsService::class)->forAttendee($this->getEventId(), $this->getId()),
            /** @var array<int, array{id: int, title: string, short_reminder: ?string}> */
            'community_rule_reminders' => $this->communityRuleReminders ?? app(FerryTicketDetailsService::class)->communityRuleReminders($this->getEventId()),
            'product_id' => $this->getProductId(),
            'product_price_id' => $this->getProductPriceId(),
            'product' => $this->when((bool) $this->getProduct(), fn () => new ProductMinimalResourcePublic($this->getProduct())),
            'event_occurrence_id' => $this->getEventOccurrenceId(),
            'event_occurrence' => $this->when(
                (bool) $this->getEventOccurrence(),
                fn () => new EventOccurrenceResourcePublic(
                    $this->getEventOccurrence(),
                    includeOnlineConnectionDetails: $includeOnlineConnectionDetails,
                ),
            ),
            'locale' => $this->getLocale(),
            'is_checked_in' => $this->when(
                $this->getCheckIns() !== null,
                fn () => $this->getCheckIns()->isNotEmpty(),
            ),
        ];
    }
}
