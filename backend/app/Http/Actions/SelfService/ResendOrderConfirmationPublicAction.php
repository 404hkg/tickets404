<?php

namespace HiEvents\Http\Actions\SelfService;

use Dedoc\Scramble\Attributes\QueryParameter;
use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\SelfService\DTO\ResendEmailPublicDTO;
use HiEvents\Services\Application\Handlers\SelfService\ResendOrderConfirmationPublicHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class ResendOrderConfirmationPublicAction extends BaseAction
{
    public function __construct(
        private readonly ResendOrderConfirmationPublicHandler $handler
    ) {}

    #[QueryParameter('owner_access_token', description: 'Signed order-owner access token included in order emails.', type: 'string')]
    public function __invoke(
        Request $request,
        int $eventId,
        string $orderShortId
    ): JsonResponse {
        try {
            $this->handler->handle(ResendEmailPublicDTO::from([
                'eventId' => $eventId,
                'orderShortId' => $orderShortId,
                'attendeeShortId' => null,
                'ipAddress' => $this->getClientIp($request),
                'userAgent' => $request->userAgent(),
                'ownerAccessToken' => $request->query('owner_access_token'),
            ]));

            return $this->jsonResponse([
                'message' => __('Order confirmation resent successfully'),
            ]);
        } catch (SelfServiceDisabledException $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode());
        } catch (ResourceNotFoundException $e) {
            return $this->errorResponse($e->getMessage(), 404);
        }
    }
}
