<?php

namespace HiEvents\Http\Actions\Orders;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Exceptions\RefundRequestFailedException;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Resources\Order\OrderResource;
use HiEvents\Services\Application\Handlers\Order\CancelOrderHandler;
use HiEvents\Services\Application\Handlers\Order\DTO\CancelOrderDTO;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class CancelOrderAction extends BaseAction
{
    public function __construct(
        private readonly CancelOrderHandler $cancelOrderHandler,
    ) {}

    /**
     * @throws Throwable
     * @throws ValidationException
     */
    public function __invoke(int $eventId, int $orderId, Request $request): JsonResponse|Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        if ($request->boolean('refund')) {
            $this->requirePermission(Permission::ISSUE_REFUNDS);
        }

        $request->validate(['notify_buyer' => 'sometimes|boolean']);

        try {
            $order = $this->cancelOrderHandler->handle(new CancelOrderDTO(
                eventId: $eventId,
                orderId: $orderId,
                refund: $request->boolean('refund'),
                notifyBuyer: $request->has('notify_buyer') ? $request->boolean('notify_buyer') : null,
            ));
        } catch (ResourceConflictException $e) {
            return $this->errorResponse($e->getMessage(), HttpResponse::HTTP_CONFLICT);
        } catch (RefundRequestFailedException $exception) {
            return $this->jsonResponse([
                'message' => $exception->getMessage(),
                'errors' => ['refund' => [$exception->getMessage()]],
                'error_code' => 'REFUND_REQUEST_FAILED',
            ], 422);
        } catch (ApiErrorException|RefundNotPossibleException $exception) {
            throw ValidationException::withMessages([
                'refund' => $exception instanceof ApiErrorException
                    ? 'Stripe error: '.$exception->getMessage()
                    : $exception->getMessage(),
            ]);
        }

        return $this->resourceResponse(OrderResource::class, $order);
    }
}
