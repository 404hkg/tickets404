<?php

namespace HiEvents\Http\Actions\SelfService;

use Dedoc\Scramble\Attributes\QueryParameter;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\SelfService\DTO\ResendEmailPublicDTO;
use HiEvents\Services\Application\Handlers\SelfService\ResendAttendeeTicketPublicHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class ResendAttendeeTicketPublicAction extends BaseAction
{
    public function __construct(
        private readonly ResendAttendeeTicketPublicHandler $handler
    ) {}

    #[QueryParameter('owner_access_token', description: 'Signed order-owner access token included in order emails.', type: 'string')]
    public function __invoke(
        Request $request,
        int $eventId,
        string $orderShortId,
        string $attendeeShortId
    ): JsonResponse {
        try {
            $this->handler->handle(ResendEmailPublicDTO::from([
                'eventId' => $eventId,
                'orderShortId' => $orderShortId,
                'attendeeShortId' => $attendeeShortId,
                'ipAddress' => $this->getClientIp($request),
                'userAgent' => $request->userAgent(),
                'ownerAccessToken' => $request->query('owner_access_token'),
            ]));

            return $this->jsonResponse([
                'message' => __('Ticket resent successfully'),
            ]);
        } catch (SelfServiceDisabledException $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode());
        } catch (ResourceNotFoundException $e) {
            return $this->errorResponse($e->getMessage(), 404);
        } catch (ResourceConflictException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_CONFLICT);
        }
    }
}
