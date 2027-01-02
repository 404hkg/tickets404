<?php

declare(strict_types=1);

namespace HiEvents\Services\Application\Handlers\Order;

use Carbon\Carbon;
use Exception;
use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Enums\AttendeeDetailsCollectionMethod;
use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\AttendeeDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\ProductPriceDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\QuestionDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\ProductPriceDomainObject;
use HiEvents\DomainObjects\SeatClaimDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Enterprise\Seating\Services\Domain\EventSeatMapLookupService;
use HiEvents\Enterprise\Seating\Services\Domain\SeatClaimService;
use HiEvents\Enterprise\Seating\Services\Domain\SeatedOrderCompletionGuard;
use HiEvents\Events\OrderStatusChangedEvent;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Helper\IdHelper;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\AffiliateRepositoryInterface;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\Interfaces\ProductPriceRepositoryInterface;
use HiEvents\Repository\Interfaces\QuestionAnswerRepositoryInterface;
use HiEvents\Repository\Interfaces\QuestionRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\DTO\CompleteOrderDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\CompleteOrderOrderDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\CompleteOrderProductDataDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\CreatedProductDataDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\OrderQuestionsDTO;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Domain\Order\OccurrenceStatusValidator;
use HiEvents\Services\Domain\Order\RefundPolicyAcknowledgementService;
use HiEvents\Services\Domain\Product\ProductQuantityUpdateService;
use HiEvents\Services\Domain\Question\QuestionVisibilityService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use HiEvents\Services\Infrastructure\Session\CheckoutSessionManagementService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * @todo - Tidy this up
 */
class CompleteOrderHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly AffiliateRepositoryInterface $affiliateRepository,
        private readonly AttendeeRepositoryInterface $attendeeRepository,
        private readonly QuestionAnswerRepositoryInterface $questionAnswersRepository,
        private readonly ProductQuantityUpdateService $productQuantityUpdateService,
        private readonly ProductPriceRepositoryInterface $productPriceRepository,
        private readonly DomainEventDispatcherService $domainEventDispatcherService,
        private readonly EventSettingsRepositoryInterface $eventSettingsRepository,
        private readonly CheckoutSessionManagementService $sessionManagementService,
        private readonly OccurrenceStatusValidator $occurrenceStatusValidator,
        private readonly SeatClaimService $seatClaimService,
        private readonly SeatedOrderCompletionGuard $seatedOrderCompletionGuard,
        private readonly EventSeatMapLookupService $eventSeatMapLookup,
        private readonly TransactionLockService $transactionLockService,
        private readonly QuestionRepositoryInterface $questionRepository,
        private readonly QuestionVisibilityService $questionVisibilityService,
        private readonly FerryCheckoutService $ferryCheckoutService,
        private readonly RefundPolicyAcknowledgementService $refundPolicyAcknowledgementService,
    ) {}

    /**
     * @throws ResourceNotFoundException|ResourceConflictException|RuntimeException
     */
    public function handle(string $orderShortId, CompleteOrderDTO $orderData): OrderDomainObject
    {
        /** @var EventSettingDomainObject $eventSettings */
        $eventSettings = $this->eventSettingsRepository->findFirstWhere([
            'event_id' => $orderData->event_id,
        ]);

        [$updatedOrder, $isResubmission] = DB::transaction(function () use ($orderData, $orderShortId, $eventSettings) {
            $orderDTO = $orderData->order;

            $this->transactionLockService->lockOrder($orderShortId);

            $order = $this->getOrder($orderShortId);

            if ($order->getEventId() !== $orderData->event_id) {
                throw new ResourceNotFoundException(__('Order not found'));
            }

            $this->occurrenceStatusValidator->assertOrderOccurrencesArePurchasable($order);

            $this->seatedOrderCompletionGuard->assertSeatsHeld($order);

            $isResubmission = $order->getEmail() !== null;
            if ($isResubmission) {
                if (! $this->ferryCheckoutService->hasBookings($order->getId())) {
                    throw new ResourceConflictException(__('This order has already been processed'));
                }
            }

            $ferryTotal = $this->ferryCheckoutService->quote($order, $orderData->products);
            $previousFerryTotal = $isResubmission ? $this->ferryCheckoutService->totalForOrder($order->getId()) : 0;
            $requiresIntentCancellation = $isResubmission && $ferryTotal !== $previousFerryTotal;
            if ($ferryTotal !== 0.0 || $previousFerryTotal !== 0.0) {
                $order->setTotalGross(round($order->getTotalGross() - $previousFerryTotal + $ferryTotal, 2));
                $order->setTotalBeforeAdditions(round($order->getTotalBeforeAdditions() - $previousFerryTotal + $ferryTotal, 2));
            }
            if (! $order->isPaymentRequired()) {
                $this->refundPolicyAcknowledgementService->accept($order, $orderData->refund_policy_acknowledged);
            }
            $updatedOrder = $this->updateOrder($order, $orderDTO);

            $questionsById = $this->questionVisibilityService->keyById(
                $this->questionRepository
                    ->loadRelation(ProductDomainObject::class)
                    ->findWhere([QuestionDomainObjectAbstract::EVENT_ID => $orderData->event_id])
            );
            $orderAnswers = $this->answersByQuestionId($orderDTO->questions);

            $this->createAttendees(
                $orderData->products,
                $order,
                $orderDTO,
                $eventSettings,
                $questionsById,
                $orderAnswers,
                $orderData->community_rules,
                $isResubmission,
                $orderData->individual_attendee_details,
            );

            if ($orderData->order->questions) {
                $this->createOrderQuestions($orderDTO->questions, $order, $questionsById, $orderAnswers, $isResubmission);
            }

            if ($requiresIntentCancellation) {
                app(FerryPaymentIntentCancellationService::class)->cancelForOrder($order->getId());
            }

            if (! $order->isPaymentRequired()) {
                $this->productQuantityUpdateService->updateQuantitiesFromOrder($updatedOrder);
            }

            return [$updatedOrder, $isResubmission];
        });

        if (! $isResubmission || $updatedOrder->isOrderCompleted()) {
            event(new OrderStatusChangedEvent(
                order: $updatedOrder,
                sendEmails: true,
                createInvoice: $eventSettings->getEnableInvoicing(),
            ));
        }

        if ($updatedOrder->isOrderCompleted()) {
            $this->domainEventDispatcherService->dispatch(
                new OrderEvent(
                    type: DomainEventType::ORDER_CREATED,
                    orderId: $updatedOrder->getId(),
                )
            );
        }

        return $updatedOrder;
    }

    /**
     * @param  Collection<CompleteOrderProductDataDTO>  $orderProducts
     *
     * @throws Exception
     */
    private function createAttendees(
        Collection $orderProducts,
        OrderDomainObject $order,
        CompleteOrderOrderDTO $orderDTO,
        EventSettingDomainObject $eventSettings,
        Collection $questionsById,
        array $orderAnswers,
        ?array $communityRules,
        bool $isResubmission,
        bool $individualAttendeeDetails,
    ): void {
        $inserts = [];
        $createdProductData = collect();

        $productsPrices = $this->productPriceRepository->findWhereIn(
            field: ProductPriceDomainObjectAbstract::ID,
            values: $orderProducts->pluck('product_price_id')->toArray(),
        );

        $this->validateProductPriceIdsMatchOrder($order, $productsPrices);

        $isPerOrderCollection = ! $individualAttendeeDetails
            && $eventSettings->getAttendeeDetailsCollectionMethod() === AttendeeDetailsCollectionMethod::PER_ORDER->name;
        $this->validateTicketProductsCount($order, $orderProducts);

        $existingAttendees = $isResubmission
            ? DB::table('attendees')->where('order_id', $order->getId())->orderBy('id')->get()
            : collect();
        $unassignedSeatClaims = ! $isResubmission && $this->eventSeatMapLookup->existsForEvent($order->getEventId())
            ? $this->seatClaimService->claimsForOrder($order->getId())
            : collect();
        $orderHasSeatClaims = $unassignedSeatClaims->isNotEmpty();
        $unseatedRemainingByItem = $order->getOrderItems()
            ->mapWithKeys(fn (OrderItemDomainObject $item) => [$item->getId() => $item->getQuantity()
                - $unassignedSeatClaims->filter(fn (SeatClaimDomainObject $claim) => $claim->getOrderItemId() === $item->getId())->count()]);

        foreach ($orderProducts as $attendee) {
            $productId = $productsPrices->first(
                fn (ProductPriceDomainObject $productPrice) => $productPrice->getId() === $attendee->product_price_id)
                ->getProductId();
            $productType = $this->getProductTypeFromPriceId($attendee->product_price_id, $order->getOrderItems());
            $product = $productsPrices->first(
                fn (ProductPriceDomainObject $productPrice) => $productPrice->getId() === $attendee->product_price_id
            )?->getProduct();

            if ($productType !== ProductType::TICKET->name
                || $product?->getIsAddonOnly()
                || $product?->getType() === 'DONATION') {
                $createdProductData->push(new CreatedProductDataDTO(
                    productRequestData: $attendee,
                    shortId: null,
                ));

                continue;
            }

            if ($isResubmission) {
                $key = $existingAttendees->search(fn ($existing) => (int) $existing->product_price_id === $attendee->product_price_id
                    && ($attendee->seat_uid === null || $existing->seat_uid === $attendee->seat_uid));
                if ($key === false) {
                    throw new ResourceConflictException(__('The selected seats do not match the tickets in this order'));
                }
                $existing = $existingAttendees->pull($key);
                DB::table('attendees')->where('id', $existing->id)->where('order_id', $order->getId())->update([
                    'first_name' => $isPerOrderCollection ? $orderDTO->first_name : $attendee->first_name,
                    'last_name' => $isPerOrderCollection ? $orderDTO->last_name : $attendee->last_name,
                    'email' => $isPerOrderCollection ? $orderDTO->email : $attendee->email,
                    'status' => $order->isPaymentRequired() ? AttendeeStatus::AWAITING_PAYMENT->name : AttendeeStatus::ACTIVE->name,
                    'updated_at' => now(),
                ]);
                $createdProductData->push(new CreatedProductDataDTO(productRequestData: $attendee, shortId: $existing->short_id));

                continue;
            }

            $seatClaim = $this->takeSeatClaim($unassignedSeatClaims, $attendee);
            $orderItem = $seatClaim === null
                ? $this->takeUnseatedOrderItem($order, $unseatedRemainingByItem, $attendee->product_price_id)
                : $order->getOrderItems()->first(fn (OrderItemDomainObject $item) => $item->getId() === $seatClaim->getOrderItemId());

            if ($orderItem === null) {
                throw new ResourceConflictException(__('The selected seats do not match the tickets in this order'));
            }

            $shortId = IdHelper::shortId(IdHelper::ATTENDEE_PREFIX);

            $inserts[] = [
                AttendeeDomainObjectAbstract::EVENT_ID => $order->getEventId(),
                AttendeeDomainObjectAbstract::PRODUCT_ID => $productId,
                AttendeeDomainObjectAbstract::PRODUCT_PRICE_ID => $attendee->product_price_id,
                AttendeeDomainObjectAbstract::EVENT_OCCURRENCE_ID => $orderItem->getEventOccurrenceId(),
                AttendeeDomainObjectAbstract::STATUS => $order->isPaymentRequired()
                    ? AttendeeStatus::AWAITING_PAYMENT->name
                    : AttendeeStatus::ACTIVE->name,
                AttendeeDomainObjectAbstract::EMAIL => $isPerOrderCollection ? $orderDTO->email : $attendee->email,
                AttendeeDomainObjectAbstract::FIRST_NAME => $isPerOrderCollection ? $orderDTO->first_name : $attendee->first_name,
                AttendeeDomainObjectAbstract::LAST_NAME => $isPerOrderCollection ? $orderDTO->last_name : $attendee->last_name,
                AttendeeDomainObjectAbstract::ORDER_ID => $order->getId(),
                AttendeeDomainObjectAbstract::PUBLIC_ID => IdHelper::publicId(IdHelper::ATTENDEE_PREFIX),
                AttendeeDomainObjectAbstract::SHORT_ID => $shortId,
                AttendeeDomainObjectAbstract::LOCALE => $order->getLocale(),
                AttendeeDomainObjectAbstract::SEAT_UID => $seatClaim?->getSeatUid(),
                AttendeeDomainObjectAbstract::SEAT_LABEL => $seatClaim?->getSeatLabel(),
            ];

            $createdProductData->push(new CreatedProductDataDTO(
                productRequestData: $attendee,
                shortId: $shortId,
            ));
        }

        if ($unassignedSeatClaims->isNotEmpty() || $existingAttendees->isNotEmpty()) {
            throw new ResourceConflictException(__('The selected seats do not match the tickets in this order'));
        }

        if (! $isResubmission && ! $this->attendeeRepository->insert($inserts)) {
            throw new RuntimeException(__('Failed to create attendee'));
        }

        if ($orderHasSeatClaims) {
            $this->seatClaimService->pairWithAttendees($order->getId());
        }

        $this->ferryCheckoutService->saveForAttendees($order, $createdProductData, $communityRules);

        $this->createProductQuestions(
            createdAttendees: $createdProductData,
            order: $order,
            productPrices: $productsPrices,
            questionsById: $questionsById,
            orderAnswers: $orderAnswers,
            isResubmission: $isResubmission,
        );
    }

    /**
     * @param  Collection<SeatClaimDomainObject>  $unassignedSeatClaims
     *
     * @throws ResourceConflictException
     */
    private function takeSeatClaim(Collection $unassignedSeatClaims, CompleteOrderProductDataDTO $attendee): ?SeatClaimDomainObject
    {
        $key = $unassignedSeatClaims->search(
            fn (SeatClaimDomainObject $claim) => $claim->getProductPriceId() === $attendee->product_price_id
                && ($attendee->seat_uid === null || $claim->getSeatUid() === $attendee->seat_uid)
        );

        if ($key !== false) {
            return $unassignedSeatClaims->pull($key);
        }

        if ($attendee->seat_uid !== null) {
            throw new ResourceConflictException(__('One of the selected seats does not belong to this order'));
        }

        return null;
    }

    /**
     * @param  Collection<int, int>  $unseatedRemainingByItem
     */
    private function takeUnseatedOrderItem(OrderDomainObject $order, Collection $unseatedRemainingByItem, int $productPriceId): ?OrderItemDomainObject
    {
        $orderItem = $order->getOrderItems()->first(
            fn (OrderItemDomainObject $item) => $item->getProductPriceId() === $productPriceId
                && $unseatedRemainingByItem->get($item->getId(), 0) > 0
        );

        if ($orderItem !== null) {
            $unseatedRemainingByItem->put($orderItem->getId(), $unseatedRemainingByItem->get($orderItem->getId()) - 1);
        }

        return $orderItem;
    }

    private function createOrderQuestions(
        Collection $questions,
        OrderDomainObject $order,
        Collection $questionsById,
        array $orderAnswers,
        bool $isResubmission,
    ): void {
        $questions->each(function (OrderQuestionsDTO $orderQuestionsDTO) use ($order, $questionsById, $orderAnswers, $isResubmission) {
            if ($isResubmission) {
                $this->questionAnswersRepository->deleteWhere([
                    'order_id' => $order->getId(),
                    'question_id' => $orderQuestionsDTO->question_id,
                    'product_id' => null,
                    'attendee_id' => null,
                ]);
            }
            $answer = $this->extractAnswer($orderQuestionsDTO->response);
            if ($answer === null) {
                return;
            }

            if (! $this->questionVisibilityService->shouldKeepAnswer((int) $orderQuestionsDTO->question_id, $questionsById, $orderAnswers)) {
                return;
            }
            $this->questionAnswersRepository->create([
                'question_id' => $orderQuestionsDTO->question_id,
                'answer' => $answer,
                'order_id' => $order->getId(),
            ]);
        });
    }

    /**
     * @param  Collection<CreatedProductDataDTO>  $createdAttendees
     * @param  Collection<ProductPriceDomainObject>  $productPrices
     *
     * @throws ResourceConflictException|Exception
     */
    private function createProductQuestions(
        Collection $createdAttendees,
        OrderDomainObject $order,
        Collection $productPrices,
        Collection $questionsById,
        array $orderAnswers,
        bool $isResubmission,
    ): void {
        $newAttendees = $this->attendeeRepository->findWhereIn(
            field: AttendeeDomainObjectAbstract::SHORT_ID,
            values: $createdAttendees->pluck('shortId')->toArray(),
        );

        foreach ($createdAttendees as $createdAttendee) {
            $productRequestData = $createdAttendee->productRequestData;

            if ($productRequestData->questions === null) {
                continue;
            }

            $productId = $productPrices->first(
                fn (ProductPriceDomainObject $productPrice) => $productPrice->getId() === $productRequestData->product_price_id
            )->getProductId();

            $insertedAttendee = $newAttendees->first(
                fn (AttendeeDomainObject $attendee) => $attendee->getShortId() === $createdAttendee->shortId,
            );

            $attendeeAnswers = $this->answersByQuestionId($productRequestData->questions);

            foreach ($productRequestData->questions as $question) {
                if ($isResubmission) {
                    $this->questionAnswersRepository->deleteWhere([
                        'order_id' => $order->getId(),
                        'question_id' => $question->question_id,
                        'product_id' => $productId,
                        'attendee_id' => $insertedAttendee?->getId(),
                    ]);
                }
                $answer = $this->extractAnswer($question->response);
                if ($answer === null) {
                    continue;
                }

                if (! $this->questionVisibilityService->shouldKeepAnswer(
                    (int) $question->question_id,
                    $questionsById,
                    $orderAnswers,
                    $attendeeAnswers,
                    $productId,
                )) {
                    continue;
                }

                $this->questionAnswersRepository->create([
                    'question_id' => $question->question_id,
                    'answer' => $answer,
                    'order_id' => $order->getId(),
                    'product_id' => $productId,
                    'attendee_id' => $insertedAttendee?->getId(),
                ]);
            }
        }
    }

    private function answersByQuestionId(?Collection $questions): array
    {
        return $this->questionVisibilityService->answersByQuestionId(
            ($questions ?? collect())
                ->map(fn (OrderQuestionsDTO $question) => [
                    'question_id' => $question->question_id,
                    'response' => $question->response,
                ])
                ->all()
        );
    }

    private function extractAnswer(array $response): mixed
    {
        $answer = array_key_exists('answer', $response) ? $response['answer'] : $response;

        if ($answer === null || $answer === '' || $answer === []) {
            return null;
        }

        return $answer;
    }

    /**
     * @throws ResourceConflictException
     */
    private function validateOrder(OrderDomainObject $order): void
    {
        if (Carbon::createFromTimeString($order->getReservedUntil())->isPast()) {
            throw new ResourceConflictException(__('This order has expired'));
        }

        if ($order->getStatus() !== OrderStatus::RESERVED->name) {
            throw new ResourceConflictException(__('This order has already been processed'));
        }
    }

    /**
     * @throws ResourceConflictException
     */
    private function getOrder(string $orderShortId): OrderDomainObject
    {
        $order = $this->orderRepository
            ->loadRelation(
                new Relationship(
                    domainObject: OrderItemDomainObject::class,
                    nested: [new Relationship(ProductDomainObject::class, name: 'product')]
                ))
            ->findByShortId($orderShortId);

        if ($order === null) {
            throw new ResourceNotFoundException(__('Order not found'));
        }

        if ($order->getSessionId() === null
            || ! $this->sessionManagementService->verifySession($order->getSessionId())) {
            throw new UnauthorizedException(
                __('Sorry, we could not verify your session. Please restart your order.')
            );
        }

        $this->validateOrder($order);

        return $order;
    }

    private function updateOrder(OrderDomainObject $order, CompleteOrderOrderDTO $orderDTO): OrderDomainObject
    {
        $updatedOrder = $this->orderRepository
            ->loadRelation(OrderItemDomainObject::class)
            ->updateFromArray(
                $order->getId(),
                [
                    OrderDomainObjectAbstract::ADDRESS => $orderDTO->address ?? $order->getAddress(),
                    OrderDomainObjectAbstract::FIRST_NAME => $orderDTO->first_name,
                    OrderDomainObjectAbstract::LAST_NAME => $orderDTO->last_name,
                    OrderDomainObjectAbstract::EMAIL => $orderDTO->email,
                    OrderDomainObjectAbstract::TOTAL_GROSS => $order->getTotalGross(),
                    OrderDomainObjectAbstract::TOTAL_BEFORE_ADDITIONS => $order->getTotalBeforeAdditions(),
                    OrderDomainObjectAbstract::PAYMENT_STATUS => $order->isPaymentRequired()
                        ? OrderPaymentStatus::AWAITING_PAYMENT->name
                        : OrderPaymentStatus::NO_PAYMENT_REQUIRED->name,
                    OrderDomainObjectAbstract::STATUS => $order->isPaymentRequired()
                        ? OrderStatus::RESERVED->name
                        : OrderStatus::COMPLETED->name,
                    OrderDomainObjectAbstract::OPTED_INTO_MARKETING_AT => $orderDTO->opted_into_marketing
                        ? Carbon::now()
                        : null,
                ]
            );

        if (! $order->isPaymentRequired() && $updatedOrder->getAffiliateId()) {
            $this->affiliateRepository->incrementSales(
                $updatedOrder->getAffiliateId(),
                $updatedOrder->getTotalGross()
            );
        }

        return $updatedOrder;
    }

    /**
     * @throws ResourceConflictException
     */
    private function validateProductPriceIdsMatchOrder(OrderDomainObject $order, Collection $productsPrices): void
    {
        $orderProductPriceIds = $order->getOrderItems()
            ?->map(fn (OrderItemDomainObject $orderItem) => $orderItem->getProductPriceId())->toArray();

        $productsPricesIds = $productsPrices->map(fn (ProductPriceDomainObject $productPrice) => $productPrice->getId());

        if ($productsPricesIds->diff($orderProductPriceIds)->isNotEmpty()) {
            throw new ResourceConflictException(__('There is an unexpected product price ID in the order'));
        }
    }

    /**
     * @throws ResourceConflictException
     */
    private function validateTicketProductsCount(OrderDomainObject $order, Collection $attendees): void
    {
        $orderItems = $order->getOrderItems() ?? collect();

        $orderTicketCountsByPriceId = $orderItems
            ->filter(fn (OrderItemDomainObject $orderItem) => $this->isGuestOrderItem($orderItem))
            ->groupBy(fn (OrderItemDomainObject $orderItem) => $orderItem->getProductPriceId())
            ->map(fn (Collection $items) => $items->sum(fn (OrderItemDomainObject $item) => $item->getQuantity()));

        $attendeeTicketCountsByPriceId = $attendees
            ->filter(
                fn (CompleteOrderProductDataDTO $attendee) => $this->getProductTypeFromPriceId(
                    $attendee->product_price_id,
                    $orderItems
                ) === ProductType::TICKET->name
                    && $this->isGuestOrderItem($orderItems->first(
                        fn (OrderItemDomainObject $item) => $item->getProductPriceId() === $attendee->product_price_id
                    )))
            ->countBy(fn (CompleteOrderProductDataDTO $attendee) => $attendee->product_price_id);

        foreach ($orderTicketCountsByPriceId as $priceId => $expectedCount) {
            if (($attendeeTicketCountsByPriceId[$priceId] ?? 0) !== $expectedCount) {
                throw new ResourceConflictException(
                    __('The number of attendees does not match the number of tickets in the order')
                );
            }
        }
    }

    private function getProductTypeFromPriceId(int $priceId, Collection $orderItems): string
    {
        return $orderItems->first(fn (OrderItemDomainObject $orderItem) => $orderItem->getProductPriceId() === $priceId)
            ->getProductType();
    }

    private function isGuestOrderItem(OrderItemDomainObject $orderItem): bool
    {
        $product = $orderItem->getProduct();

        return $orderItem->getProductType() === ProductType::TICKET->name
            && ! $product?->getIsAddonOnly()
            && $product?->getType() !== 'DONATION';
    }
}
