<?php

namespace HiEvents\Http\Actions\Ferry\Public;

use HiEvents\Helper\Url;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FerryWaitlistActionPublic extends BaseAction
{
    public function __construct(
        private readonly FerryWaitlistService $waitlist,
        private readonly FerryCheckoutService $checkout,
    ) {}

    public function sailings(int $eventId): JsonResponse
    {
        return $this->jsonResponse($this->checkout->requirements($eventId)['sailings'], wrapInData: true);
    }

    public function join(Request $request, int $eventId, int $sailingId): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'attendee_short_ids' => ['required', 'array', 'min:1', 'max:30'],
            'attendee_short_ids.*' => ['required', 'string', 'max:255'],
            'preference' => ['required', 'in:ANY_SINGLE_SEAT,WHOLE_GROUP'],
        ])->validate();
        if (count($data['attendee_short_ids']) !== count(array_unique($data['attendee_short_ids']))) {
            throw ValidationException::withMessages(['attendee_short_ids' => __('Attendees must not be duplicated.')]);
        }

        $result = $this->waitlist->join($eventId, $sailingId, $data['attendee_short_ids'], $data['preference']);
        $token = $result['manage_token'];
        unset($result['manage_token']);
        $result['leave_url'] = Url::getApiUrl("public/events/{$eventId}/ferry/waitlist/{$token}/leave");

        return $this->jsonResponse($result, 201, true);
    }

    public function leave(Request $request, int $eventId, string $token): JsonResponse|Response
    {
        if ($request->isMethod('GET')) {
            return response()->view('ferry.waitlist-leave', [
                'leave_url' => Url::getApiUrl("public/events/{$eventId}/ferry/waitlist/{$token}/leave"),
            ]);
        }
        $this->waitlist->leave($token, $eventId);

        if (! $request->expectsJson()) {
            return response()->view('ferry.waitlist-result', ['message' => __('You have left the ferry waitlist.')]);
        }

        return $this->noContentResponse();
    }

    public function rejoin(Request $request, int $eventId, string $token): JsonResponse|Response
    {
        if ($request->isMethod('GET')) {
            return response()->view('ferry.waitlist-rejoin', [
                'rejoin_url' => Url::getApiUrl("public/events/{$eventId}/ferry/waitlist/{$token}/rejoin"),
            ]);
        }

        $result = $this->waitlist->rejoin($token, $eventId);
        if (! $request->expectsJson()) {
            return response()->view('ferry.waitlist-result', ['message' => __('You have rejoined the ferry waitlist at position #:position.', ['position' => $result['position']])]);
        }

        return $this->jsonResponse($result);
    }

    public function confirm(Request $request, int $eventId, string $token): JsonResponse|Response
    {
        if ($request->isMethod('GET')) {
            return response()->view('ferry.waitlist-action', $this->waitlist->offerPage($token, $eventId));
        }

        $data = Validator::make($request->all(), [
            '_action' => ['required', 'in:claim,release'],
            'attendee_short_ids' => ['sometimes', 'array', 'max:30'],
            'attendee_short_ids.*' => ['required', 'string', 'max:255'],
        ])->validate();
        if (isset($data['attendee_short_ids'])
            && count($data['attendee_short_ids']) !== count(array_unique($data['attendee_short_ids']))) {
            throw ValidationException::withMessages(['attendee_short_ids' => __('Attendees must not be duplicated.')]);
        }

        $result = $this->waitlist->processOfferAction(
            $token,
            $eventId,
            $data['_action'],
            $data['attendee_short_ids'] ?? [],
        );
        if (! $request->expectsJson()) {
            $message = $result['message'] ?? match ($result['status']) {
                'CLAIMED' => __('Your ferry booking has been updated.'),
                'LEFT' => __('You have left the ferry waitlist.'),
                default => __('This ferry offer is no longer available.'),
            };

            return response()->view('ferry.waitlist-result', ['message' => $message]);
        }

        return $this->jsonResponse($result);
    }
}
