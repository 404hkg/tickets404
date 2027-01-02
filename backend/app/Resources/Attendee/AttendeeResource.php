<?php

namespace HiEvents\Resources\Attendee;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\Enums\QuestionBelongsTo;
use HiEvents\Resources\CheckInList\AttendeeCheckInResource;
use HiEvents\Resources\EventOccurrence\EventOccurrenceResource;
use HiEvents\Resources\Order\OrderResource;
use HiEvents\Resources\Product\ProductResource;
use HiEvents\Resources\Question\QuestionAnswerViewResource;
use HiEvents\Services\Domain\Auth\Access\AccountUserAccessService;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AttendeeDomainObject
 */
class AttendeeResource extends JsonResource
{
    private ?array $ferryBookings;

    private ?array $communityRuleReminders;

    public function __construct($resource, ?array $ferryBookings = null, ?array $communityRuleReminders = null)
    {
        parent::__construct($resource);
        $this->ferryBookings = $ferryBookings;
        $this->communityRuleReminders = $communityRuleReminders;
    }

    public static function collection($resource): AttendeeResourceCollection
    {
        return new AttendeeResourceCollection($resource, self::class);
    }

    public function toArray(Request $request): array
    {
        $ferryBookings = $this->ferryBookings ?? app(FerryTicketDetailsService::class)->forAttendee($this->getEventId(), $this->getId());
        if (app(AccountUserAccessService::class)->isWithheldFromCurrentUser(Permission::VIEW_FINANCIALS)) {
            $ferryBookings = array_map(function (array $booking) {
                unset($booking['price']);

                return $booking;
            }, $ferryBookings);
        }

        return [
            'id' => $this->getId(),
            'order_id' => $this->getOrderId(),
            'product_id' => $this->getProductId(),
            'product_price_id' => $this->getProductPriceId(),
            'event_id' => $this->getEventId(),
            'email' => $this->getEmail(),
            /** @var 'ACTIVE'|'AWAITING_PAYMENT'|'CANCELLED' */
            'status' => $this->getStatus(),
            'pending_refund' => $this->hasPendingRefund(),
            'first_name' => $this->getFirstName(),
            'last_name' => $this->getLastName(),
            'public_id' => $this->getPublicId(),
            'short_id' => $this->getShortId(),
            'event_occurrence_id' => $this->getEventOccurrenceId(),
            'seat_uid' => $this->getSeatUid(),
            'seat_label' => $this->getSeatLabel(),
            /** @var array<int, array{direction: 'OUTBOUND'|'RETURN', sailing_id: int, price?: float, departure_pier: array{name: string, symbol: string, colour: string, is_tbc: bool}, departs_at: string, arrives_at: ?string, arrival_label: ?string, boat_name: ?string}> */
            'ferry_bookings' => $ferryBookings,
            /** @var array<int, array{id: int, title: string, short_reminder: string}> */
            'community_rule_reminders' => $this->communityRuleReminders ?? app(FerryTicketDetailsService::class)->communityRuleReminders($this->getEventId()),
            'locale' => $this->getLocale(),
            'notes' => $this->getNotes(),
            'event_occurrence' => $this->when(
                ! is_null($this->getEventOccurrence()),
                fn () => new EventOccurrenceResource($this->getEventOccurrence()),
            ),
            'product' => $this->when(
                ! is_null($this->getProduct()),
                fn () => new ProductResource($this->getProduct()),
            ),
            'check_ins' => $this->when(
                condition: $this->getCheckIns() !== null,
                value: fn () => AttendeeCheckInResource::collection($this->getCheckIns()),
            ),
            'order' => $this->when(
                condition: ! is_null($this->getOrder()),
                value: fn () => new OrderResource($this->getOrder())
            ),
            'question_answers' => $this->when(
                condition: $this->getQuestionAndAnswerViews() !== null,
                value: fn () => QuestionAnswerViewResource::collection(
                    $this->getQuestionAndAnswerViews()
                        ?->filter(fn ($qav) => $qav->getBelongsTo() === QuestionBelongsTo::PRODUCT->name)
                )
            ),
            'created_at' => $this->getCreatedAt(),
            'updated_at' => $this->getUpdatedAt(),
        ];
    }
}
