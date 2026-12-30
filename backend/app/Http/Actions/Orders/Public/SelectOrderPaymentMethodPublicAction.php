<?php

namespace HiEvents\Http\Actions\Orders\Public;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Request\Order\SelectOrderPaymentMethodRequest;
use HiEvents\Resources\Order\OrderResourcePublic;
use HiEvents\Services\Application\Handlers\Order\SelectOrderPaymentMethodPublicHandler;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class SelectOrderPaymentMethodPublicAction extends BaseAction
{
    public function __construct(
        private readonly SelectOrderPaymentMethodPublicHandler $handler,
    ) {}

    public function __invoke(
        SelectOrderPaymentMethodRequest $request,
        int $eventId,
        string $orderShortId,
    ): JsonResponse {
        try {
            $order = $this->handler->handle(
                eventId: $eventId,
                orderShortId: $orderShortId,
                paymentProvider: PaymentProviders::from($request->validated('payment_provider')),
            );
        } catch (ResourceConflictException $exception) {
            return $this->errorResponse($exception->getMessage(), Response::HTTP_CONFLICT);
        }

        return $this->resourceResponse(OrderResourcePublic::class, $order);
    }
}
