<?php

namespace HiEvents\Http\Actions\Ferry\Public;

use Dedoc\Scramble\Attributes\QueryParameter;
use HiEvents\Exceptions\SelfServiceDisabledException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Ferry\FerryAssignmentPublicHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class FerryAssignmentActionPublic extends BaseAction
{
    public function __construct(
        private readonly FerryAssignmentPublicHandler $handler,
    ) {}

    /**
     * @response array{directions: array<int, array{direction: string, attendees: array<int, array{short_id: string, first_name: string, last_name: string, sailing_id: int}>, sailings: array<int, array{id: int, direction: string, departs_at: string, departure_pier: array{name: string|null}, remaining_seats: int, online_status: string, held_seats: int, is_offered: bool}>}>}
     */
    #[QueryParameter('owner_access_token', description: 'Signed order-owner access token included in order emails.', type: 'string')]
    public function show(Request $request, int $eventId, string $orderShortId): JsonResponse
    {
        try {
            return $this->jsonResponse($this->handler->assignments(
                $eventId,
                $orderShortId,
                $request->query('owner_access_token'),
            ));
        } catch (SelfServiceDisabledException $exception) {
            return $this->errorResponse($exception->getMessage(), $exception->getCode());
        } catch (ResourceNotFoundException $exception) {
            return $this->errorResponse($exception->getMessage(), 404);
        } catch (UnauthorizedException $exception) {
            return $this->errorResponse($exception->getMessage(), $exception->getCode());
        }
    }

    /**
     * @response array{directions: array<int, array{direction: string, attendees: array<int, array{short_id: string, first_name: string, last_name: string, sailing_id: int}>, sailings: array<int, array{id: int, direction: string, departs_at: string, departure_pier: array{name: string|null}, remaining_seats: int, online_status: string, held_seats: int, is_offered: bool}>}>}
     */
    #[QueryParameter('owner_access_token', description: 'Signed order-owner access token included in order emails.', type: 'string')]
    public function update(Request $request, int $eventId, string $orderShortId): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'assignments' => ['required', 'array', 'min:1', 'max:200'],
            'assignments.*.attendee_short_id' => ['required', 'string', 'max:255'],
            'assignments.*.sailing_id' => ['required', 'integer', 'min:1'],
        ])->validate();

        try {
            $assignments = array_map(fn (array $assignment) => [
                'attendee_short_id' => $assignment['attendee_short_id'],
                'sailing_id' => (int) $assignment['sailing_id'],
            ], array_values($data['assignments']));

            return $this->jsonResponse($this->handler->reassign(
                $eventId,
                $orderShortId,
                $assignments,
                $request->query('owner_access_token'),
            ));
        } catch (SelfServiceDisabledException $exception) {
            return $this->errorResponse($exception->getMessage(), $exception->getCode());
        } catch (ResourceNotFoundException $exception) {
            return $this->errorResponse($exception->getMessage(), 404);
        } catch (UnauthorizedException $exception) {
            return $this->errorResponse($exception->getMessage(), $exception->getCode());
        }
    }
}
