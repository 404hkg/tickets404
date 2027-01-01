<?php

namespace HiEvents\Http\Actions\SelfService;

use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\SelfService\RequestOrderOwnerAccessLinkPublicHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RequestOrderOwnerAccessLinkPublicAction extends BaseAction
{
    public function __construct(
        private readonly RequestOrderOwnerAccessLinkPublicHandler $handler,
    ) {}

    public function __invoke(Request $request, int $eventId, string $orderShortId): JsonResponse
    {
        $this->handler->handle(
            $eventId,
            $orderShortId,
            $this->getClientIp($request) ?? '',
            $request->userAgent(),
        );

        return $this->jsonResponse([
            'message' => __('If the order is eligible, an access link will be sent to the buyer email address.'),
        ]);
    }
}
