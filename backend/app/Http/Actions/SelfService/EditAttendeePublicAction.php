<?php

namespace HiEvents\Http\Actions\SelfService;

use Dedoc\Scramble\Attributes\QueryParameter;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Request\SelfService\EditAttendeePublicRequest;
use HiEvents\Services\Application\Handlers\SelfService\DTO\EditAttendeePublicDTO;
use HiEvents\Services\Application\Handlers\SelfService\EditAttendeePublicHandler;
use Illuminate\Http\JsonResponse;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class EditAttendeePublicAction extends BaseAction
{
    public function __construct(
        private readonly EditAttendeePublicHandler $handler
    ) {}

    #[QueryParameter('owner_access_token', description: 'Signed order-owner access token included in order emails.', type: 'string')]
    public function __invoke(
        EditAttendeePublicRequest $request,
        int $eventId,
        string $orderShortId,
        string $attendeeShortId
    ): JsonResponse {
        try {
            $result = $this->handler->handle(EditAttendeePublicDTO::from([
                'eventId' => $eventId,
                'orderShortId' => $orderShortId,
                'attendeeShortId' => $attendeeShortId,
                'firstName' => $request->input('first_name'),
                'lastName' => $request->input('last_name'),
                'email' => $request->input('email'),
                'ipAddress' => $this->getClientIp($request),
                'userAgent' => $request->userAgent(),
                'ownerAccessToken' => $request->query('owner_access_token'),
            ]));

            $response = [
                'message' => __('Attendee updated successfully'),
            ];

            if ($result->shortIdChanged && $result->newShortId) {
                $response['new_short_id'] = $result->newShortId;
            }

            return $this->jsonResponse($response);
        } catch (SelfServiceDisabledException|ResourceConflictException $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode());
        } catch (ResourceNotFoundException $e) {
            return $this->errorResponse($e->getMessage(), 404);
        }
    }
}
