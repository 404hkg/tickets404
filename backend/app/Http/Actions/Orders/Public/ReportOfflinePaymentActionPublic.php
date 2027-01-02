<?php

namespace HiEvents\Http\Actions\Orders\Public;

use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Request\Order\ReportOfflinePaymentRequest;
use HiEvents\Resources\Order\OrderResourcePublic;
use HiEvents\Services\Application\Handlers\Order\Public\ReportOfflinePaymentPublicHandler;
use HiEvents\Services\Domain\Order\OrderOwnerAuthorizationService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class ReportOfflinePaymentActionPublic extends BaseAction
{
    public function __construct(
        private readonly ReportOfflinePaymentPublicHandler $handler,
        private readonly OrderOwnerAuthorizationService $ownerAuthorizationService,
    ) {}

    public function __invoke(ReportOfflinePaymentRequest $request, int $eventId, string $orderShortId): JsonResponse
    {
        try {
            $order = $this->handler->handle(
                eventId: $eventId,
                orderShortId: $orderShortId,
                note: $request->validated('note'),
            );
        } catch (ResourceNotFoundException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ResourceConflictException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_CONFLICT);
        }

        request()->attributes->set(
            'order_owner_access',
            $this->ownerAuthorizationService->allows($order, $request->query('owner_access_token')),
        );

        return $this->resourceResponse(
            resource: OrderResourcePublic::class,
            data: $order,
        );
    }
}
