<?php

namespace HiEvents\Http\Actions\Orders\Payment;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Http\Request\Order\MarkOrderAsRefundedRequest;
use HiEvents\Resources\Order\OrderResource;
use HiEvents\Services\Domain\Order\MarkOfflineOrderRefundedService;
use Illuminate\Http\JsonResponse;

#[RequiresPermission(Permission::ISSUE_REFUNDS)]
class MarkOrderAsRefundedAction extends BaseAction
{
    public function __construct(private readonly MarkOfflineOrderRefundedService $service) {}

    public function __invoke(MarkOrderAsRefundedRequest $request, int $eventId, int $orderId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $data = $request->validated();

        return $this->resourceResponse(
            OrderResource::class,
            $this->service->mark($eventId, $orderId, $data['note'] ?? null),
        );
    }
}
