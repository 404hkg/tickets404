<?php

declare(strict_types=1);

namespace HiEvents\Enterprise\Seating\Http\Actions\Public;

use Dedoc\Scramble\Attributes\QueryParameter;
use HiEvents\Enterprise\Seating\Exceptions\SeatSelectionInvalidException;
use HiEvents\Enterprise\Seating\Exceptions\SeatsUnavailableException;
use HiEvents\Enterprise\Seating\Http\Request\MoveAttendeeSeatRequest;
use HiEvents\Enterprise\Seating\Services\Application\Handlers\DTO\ChangeAttendeeSeatPublicDTO;
use HiEvents\Enterprise\Seating\Services\Application\Handlers\Public\ChangeAttendeeSeatPublicHandler;
use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\ResponseCodes;
use HiEvents\Resources\Attendee\AttendeeResourcePublic;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class ChangeAttendeeSeatPublicAction extends BaseAction
{
    public function __construct(
        private readonly ChangeAttendeeSeatPublicHandler $handler,
    ) {}

    #[QueryParameter('owner_access_token', description: 'Signed order-owner access token included in order emails.', type: 'string')]
    public function __invoke(int $eventId, string $orderShortId, string $attendeeShortId, MoveAttendeeSeatRequest $request): JsonResponse
    {
        try {
            $attendee = $this->handler->handle(new ChangeAttendeeSeatPublicDTO(
                event_id: $eventId,
                order_short_id: $orderShortId,
                attendee_short_id: $attendeeShortId,
                seat_uid: $request->validated('seat_uid'),
                ip_address: $this->getClientIp($request) ?? '',
                user_agent: $request->userAgent(),
                owner_access_token: $request->query('owner_access_token'),
            ));
        } catch (SeatsUnavailableException $exception) {
            return $this->errorResponse(
                message: __('That seat has just been taken'),
                statusCode: ResponseCodes::HTTP_CONFLICT,
                errors: ['unavailable_seat_uids' => $exception->getSeatUids()],
            );
        } catch (SeatSelectionInvalidException $exception) {
            throw ValidationException::withMessages(['seat_uid' => $exception->getMessage()]);
        } catch (SelfServiceDisabledException $exception) {
            return $this->errorResponse($exception->getMessage(), $exception->getCode());
        } catch (ResourceNotFoundException $exception) {
            return $this->errorResponse($exception->getMessage(), ResponseCodes::HTTP_NOT_FOUND);
        } catch (UnauthorizedException $exception) {
            return $this->errorResponse($exception->getMessage(), $exception->getCode());
        }

        return $this->resourceResponse(AttendeeResourcePublic::class, $attendee);
    }
}
