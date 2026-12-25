<?php

namespace HiEvents\Http\Actions\Orders\Public;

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
