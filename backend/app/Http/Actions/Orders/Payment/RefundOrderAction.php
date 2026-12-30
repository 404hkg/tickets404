<?php

namespace HiEvents\Http\Actions\Orders\Payment;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Exceptions\RefundRequestFailedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Http\Request\Order\RefundOrderRequest;
use HiEvents\Resources\Order\OrderResource;
use HiEvents\Services\Application\Handlers\Order\DTO\RefundOrderDTO;
use HiEvents\Services\Application\Handlers\Order\GroupRefundOrderHandler;
use HiEvents\Services\Application\Handlers\Order\RefundOrderHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Throwable;

#[RequiresPermission(Permission::ISSUE_REFUNDS)]
class RefundOrderAction extends BaseAction
{
    public function __construct(
        private readonly RefundOrderHandler $refundOrderHandler,
        private readonly GroupRefundOrderHandler $groupRefundOrderHandler,
    ) {}

    /**
     * @throws Throwable
     * @throws ValidationException
     */
    public function __invoke(RefundOrderRequest $request, int $eventId, int $orderId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        try {
            if ($request->has('refund_type')) {
                $order = $this->groupRefundOrderHandler->handle($eventId, $orderId, $request->validated());

                return $this->resourceResponse(OrderResource::class, $order);
            }

            $order = $this->refundOrderHandler->handle(
                refundOrderDTO: RefundOrderDTO::fromArray(array_merge(['notify_buyer' => true], $request->validated(), [
                    'event_id' => $eventId,
                    'order_id' => $orderId,
                ]))
            );
        } catch (RefundRequestFailedException $exception) {
            return $this->jsonResponse([
                'message' => $exception->getMessage(),
                'errors' => ['amount' => [$exception->getMessage()]],
                'error_code' => 'REFUND_REQUEST_FAILED',
            ], 422);
        } catch (ApiErrorException|RefundNotPossibleException $exception) {
            throw ValidationException::withMessages([
                'amount' => $exception instanceof ApiErrorException
                    ? 'Stripe error: '.$exception->getMessage()
                    : $exception->getMessage(),
            ]);
        }

        return $this->resourceResponse(OrderResource::class, $order);
    }
}
