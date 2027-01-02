<?php

namespace HiEvents\Http\Actions\Orders\Public;

use Dedoc\Scramble\Attributes\Response as ApiResponse;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Order\PaymentLink\OrderCheckoutAccessService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class GetCheckoutRequirementsActionPublic extends BaseAction
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderCheckoutAccessService $checkoutAccessService,
        private readonly FerryCheckoutService $ferryCheckoutService,
    ) {}

    #[ApiResponse(type: "array{data: array{sailings: array{OUTBOUND: list<array{id: int, direction: string, departs_at: string, arrives_at: ?string, arrival_label: ?string, boat_name: ?string, capacity: int, staff_hold: int, remaining_seats: int, price: float, description: ?string, refund_window_hours: ?int, departure_pier: array{name: string, colour: string, symbol: string, is_tbc: bool, short_description: ?string}}>, RETURN: list<array{id: int, direction: string, departs_at: string, arrives_at: ?string, arrival_label: ?string, boat_name: ?string, capacity: int, staff_hold: int, remaining_seats: int, price: float, description: ?string, refund_window_hours: ?int, departure_pier: array{name: string, colour: string, symbol: string, is_tbc: bool, short_description: ?string}}>}, community_rules: array{settings: array{is_enabled: bool, confirmation_phrase: string, phrase_mode: 'SINGLE'|'PER_RULE', rules_version: int}, rules: list<array{id: int, title: string, body: string, short_reminder: string, is_group_only: bool, confirmation_phrase: ?string, quiz_question: ?string, quiz_options: ?list<string>, quiz_correct_answer: ?int, sort_order: int}>}}}")]
    public function __invoke(int $eventId, string $orderShortId): JsonResponse
    {
        $order = $this->orderRepository->findFirstWhere([
            OrderDomainObjectAbstract::EVENT_ID => $eventId,
            OrderDomainObjectAbstract::SHORT_ID => $orderShortId,
        ]);

        if ($order === null) {
            return $this->errorResponse(__('Order not found'), Response::HTTP_NOT_FOUND);
        }
        if (! $this->checkoutAccessService->resolve($order)->canPay()) {
            return $this->errorResponse(
                __('Sorry, we could not verify your session. Please restart your order.'),
                Response::HTTP_UNAUTHORIZED,
            );
        }

        return $this->jsonResponse($this->ferryCheckoutService->requirements($eventId, $order->getId()), wrapInData: true);
    }
}
