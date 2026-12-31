<?php

namespace HiEvents\Http\Actions\Ferry\Public;

use HiEvents\Exceptions\InvalidTicketLookupTokenException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Ferry\FerrySelfServiceHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FerrySelfServiceActionPublic extends BaseAction
{
    public function __construct(
        private readonly FerrySelfServiceHandler $handler,
    ) {}

    public function show(string $token, string $orderShortId): JsonResponse
    {
        try {
            return $this->jsonResponse($this->handler->options($token, $orderShortId));
        } catch (InvalidTicketLookupTokenException $exception) {
            return $this->errorResponse($exception->getMessage());
        }
    }

    public function change(Request $request, string $token, string $orderShortId): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'target_sailing_id' => ['required', 'integer', 'min:1'],
            'attendee_short_ids' => ['required', 'array', 'min:1', 'max:30'],
            'attendee_short_ids.*' => ['required', 'string', 'max:255'],
        ])->validate();
        if (count($data['attendee_short_ids']) !== count(array_unique($data['attendee_short_ids']))) {
            throw ValidationException::withMessages(['attendee_short_ids' => __('Attendees must not be duplicated.')]);
        }

        try {
            return $this->jsonResponse($this->handler->change(
                $token,
                $orderShortId,
                (int) $data['target_sailing_id'],
                $data['attendee_short_ids'],
            ));
        } catch (InvalidTicketLookupTokenException $exception) {
            return $this->errorResponse($exception->getMessage());
        }
    }
}
