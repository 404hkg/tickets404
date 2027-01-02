<?php

namespace HiEvents\Resources\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\Helper\Url;
use HiEvents\Resources\Attendee\AttendeeResource;
use HiEvents\Resources\BaseResource;
use HiEvents\Resources\Order\Invoice\InvoiceResource;
use HiEvents\Resources\Question\QuestionAnswerViewResource;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * @mixin OrderDomainObject
 */
class OrderResource extends BaseResource
{
    public function toArray(Request $request): array
    {
        $attendees = $this->getAttendees()?->filter(
            fn (AttendeeDomainObject $attendee) => $this->isGuestAttendee($attendee)
        );
        $attendeeCounts = $this->attendeeCounts($attendees);
        $this->setOrderItemAttendeeCounts($attendeeCounts);

        return [
            'id' => $this->getId(),
            $this->mergeWhen($this->isPermitted(Permission::EDIT) && $this->isPermitted(Permission::VIEW_FINANCIALS), fn () => [
                'short_id' => $this->getShortId(),
            ]),
            $this->mergeWhen($this->isPermitted(Permission::VIEW_FINANCIALS), fn () => [
                'total_before_additions' => $this->getTotalBeforeAdditions(),
                'total_gross' => $this->getTotalGross(),
                /** @var float */
                'ferry_total' => app(FerryCheckoutService::class)->totalForOrder($this->getId()),
                'total_tax' => $this->getTotalTax(),
                'total_fee' => $this->getTotalFee(),
                'refund_processing_fee' => $this->when($this->refundProcessingFee !== null, $this->refundProcessingFee),
                'total_refunded' => $this->getTotalRefunded(),
                'pending_refund_amount' => $this->getPendingRefundAmount(),
                'taxes_and_fees_rollup' => $this->getTaxesAndFeesRollup(),
            ]),
            /** @var 'RESERVED'|'CANCELLED'|'COMPLETED'|'AWAITING_OFFLINE_PAYMENT'|'ABANDONED' */
            'status' => $this->getStatus(),
            /** @var 'REFUND_PENDING'|'REFUND_FAILED'|'REFUNDED'|'PARTIALLY_REFUNDED'|null */
            'refund_status' => $this->getRefundStatus(),
            /** @var 'NO_PAYMENT_REQUIRED'|'AWAITING_PAYMENT'|'AWAITING_OFFLINE_PAYMENT'|'PAYMENT_FAILED'|'PAYMENT_RECEIVED'|null */
            'payment_status' => $this->getPaymentStatus(),
            'currency' => $this->getCurrency(),
            'first_name' => $this->getFirstName(),
            'last_name' => $this->getLastName(),
            'email' => $this->getEmail(),
            'created_at' => $this->getCreatedAt(),
            'refund_policy_acknowledged_at' => $this->getRefundPolicyAcknowledgedAt(),
            'public_id' => $this->getPublicId(),
            'is_partially_refunded' => $this->isPartiallyRefunded(),
            'is_fully_refunded' => $this->isFullyRefunded(),
            'is_free_order' => $this->isFreeOrder(),
            'is_manually_created' => $this->getIsManuallyCreated(),
            'box_office_id' => $this->getBoxOfficeId(),
            $this->mergeWhen($this->isBoxOfficeOrder(), fn () => [
                'box_office_operator_name' => $this->getBoxOfficeOperatorName(),
                /** @var 'CASH'|'CARD'|'COMP'|'OTHER'|'FREE'|null */
                'box_office_tender' => $this->getBoxOfficeTender(),
                'box_office_amount_tendered' => $this->when($this->isPermitted(Permission::VIEW_FINANCIALS), fn () => $this->getBoxOfficeAmountTendered()),
                'box_office_change_due' => $this->when($this->isPermitted(Permission::VIEW_FINANCIALS), fn () => $this->getBoxOfficeChangeDue()),
                'box_office_reference' => $this->getBoxOfficeReference(),
            ]),
            'address' => $this->getAddress(),
            'notes' => $this->getNotes(),
            'payment_provider' => $this->getPaymentProvider(),
            'payment_link_created_at' => $this->getPaymentLinkCreatedAt(),
            'offline_payment_reported_at' => $this->getOfflinePaymentReportedAt(),
            'offline_payment_note' => $this->getOfflinePaymentNote(),
            'payment_due_at' => $this->getPaymentDueAt(),
            $this->mergeWhen($this->isPermitted(Permission::VIEW_FINANCIALS), fn () => [
                'payment_proof_method' => $this->getPaymentProofMethod(),
                'payment_proof_reference' => $this->getPaymentProofReference(),
                'payment_proof_note' => $this->getPaymentProofNote(),
                'payment_proof_submitted_at' => $this->getPaymentProofSubmittedAt(),
                'payment_proof_rejected_reason' => $this->getPaymentProofRejectedReason(),
                'payment_proof_file_type' => $this->getPaymentProofPath() !== null
                    ? strtolower(pathinfo($this->getPaymentProofPath(), PATHINFO_EXTENSION))
                    : null,
                'payment_proof_url' => $this->getPaymentProofPath() !== null
                    ? Url::getApiUrl(sprintf('/events/%s/orders/%s/payment-proof', $this->getEventId(), $this->getId()))
                    : null,
            ]),
            'promo_code' => $this->getPromoCode(),
            'event_id' => $this->getEventId(),
            $this->mergeWhen($attendeeCounts !== null, fn () => [
                /** @var int */
                'active_attendees_count' => $attendeeCounts['active'],
                /** @var int */
                'cancelled_attendees_count' => $attendeeCounts['cancelled'],
            ]),
            'order_items' => $this->when(
                ! is_null($this->getOrderItems()),
                fn () => OrderItemResource::collection($this->getOrderItems())
            ),
            /** @var array<int, AttendeeResource>|null */
            'attendees' => $this->when(
                ! is_null($attendees),
                fn () => AttendeeResource::collection($attendees)
            ),
            'question_answers' => $this->when(
                ! is_null($this->getQuestionAndAnswerViews()),
                fn () => QuestionAnswerViewResource::collection($this->getQuestionAndAnswerViews()),
            ),
            'latest_invoice' => $this->when(
                ! is_null($this->getLatestInvoice()),
                fn () => (new InvoiceResource($this->getLatestInvoice()))->toArray($request),
            ),
        ];
    }

    /**
     * @return array{active: int, cancelled: int, by_item: array<string, array{active?: int, cancelled?: int}>}|null
     */
    private function attendeeCounts(?Collection $attendees): ?array
    {
        if ($attendees === null) {
            return null;
        }

        $counts = [
            'active' => 0,
            'cancelled' => 0,
            'by_item' => [],
        ];

        foreach ($attendees as $attendee) {
            if ($attendee->getDeletedAt() !== null) {
                continue;
            }

            $status = match ($attendee->getStatus()) {
                AttendeeStatus::CANCELLED->name => 'cancelled',
                AttendeeStatus::ACTIVE->name, AttendeeStatus::AWAITING_PAYMENT->name => 'active',
                default => null,
            };

            if ($status === null) {
                continue;
            }

            $counts[$status]++;
            $key = $this->attendeeGroupKey(
                $attendee->getProductId(),
                $attendee->getProductPriceId(),
                $attendee->getEventOccurrenceId(),
            );
            $counts['by_item'][$key][$status] = ($counts['by_item'][$key][$status] ?? 0) + 1;
        }

        return $counts;
    }

    private function isGuestAttendee(AttendeeDomainObject $attendee): bool
    {
        $product = $attendee->getProduct();

        return $product !== null
            && $product->getProductType() === ProductType::TICKET->name
            && ! $product->getIsAddonOnly()
            && $product->getType() !== 'DONATION';
    }

    private function setOrderItemAttendeeCounts(?array $attendeeCounts): void
    {
        if ($attendeeCounts === null || $this->getOrderItems() === null) {
            return;
        }

        $ticketItems = $this->getOrderItems()->filter(static fn ($orderItem) => $orderItem->getProductType() === ProductType::TICKET->name);

        foreach ($this->getOrderItems()->reject(static fn ($orderItem) => $orderItem->getProductType() === ProductType::TICKET->name) as $orderItem) {
            $orderItem->setAttendeeCounts(0, 0, $orderItem->getQuantity());
        }

        foreach ($ticketItems->groupBy(fn ($orderItem) => $this->attendeeGroupKey(
            $orderItem->getProductId(),
            $orderItem->getProductPriceId(),
            $orderItem->getEventOccurrenceId(),
        )) as $key => $items) {
            $remainingActive = $attendeeCounts['by_item'][$key]['active'] ?? 0;
            $remainingCancelled = $attendeeCounts['by_item'][$key]['cancelled'] ?? 0;
            $items = $items->sortBy(static fn ($orderItem) => $orderItem->getId())->values();

            foreach ($items as $index => $orderItem) {
                $isLastItem = $index === $items->count() - 1;
                $capacity = $orderItem->getQuantity();
                $active = $isLastItem ? $remainingActive : min($remainingActive, $capacity);
                $remainingActive -= $active;
                $remainingCapacity = max($capacity - $active, 0);
                $cancelled = $isLastItem ? $remainingCancelled : min($remainingCancelled, $remainingCapacity);
                $remainingCancelled -= $cancelled;

                $orderItem->setAttendeeCounts($active, $cancelled, $active);
            }
        }
    }

    private function attendeeGroupKey(int $productId, int $productPriceId, ?int $eventOccurrenceId): string
    {
        return $productId.':'.$productPriceId.':'.($eventOccurrenceId ?? 'null');
    }
}
