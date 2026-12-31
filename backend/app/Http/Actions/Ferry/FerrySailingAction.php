<?php

namespace HiEvents\Http\Actions\Ferry;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Resources\Ferry\FerrySailingResource;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

#[RequiresPermission(Permission::EDIT)]
class FerrySailingAction extends BaseAction
{
    public function __construct(private readonly FerryHandler $service) {}

    public function index(int $eventId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse(array_map($this->redact(...), $this->service->sailings($eventId)), wrapInData: true);
    }

    public function grouped(int $eventId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        $grouped = $this->service->grouped($eventId);
        foreach ($grouped as $direction => $sailings) {
            $grouped[$direction] = array_map($this->redact(...), $sailings);
        }

        return $this->jsonResponse($grouped, wrapInData: true);
    }

    public function create(int $eventId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->validatePricePermission($request);

        return $this->jsonResponse($this->redact($this->service->saveSailing($eventId, $request->all())), 201, true);
    }

    public function show(int $eventId, int $sailingId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->redact($this->service->sailing($eventId, $sailingId)), wrapInData: true);
    }

    public function update(int $eventId, int $sailingId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->validatePricePermission($request);

        return $this->jsonResponse($this->redact($this->service->saveSailing($eventId, $request->all(), $sailingId)), wrapInData: true);
    }

    public function delete(int $eventId, int $sailingId): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->service->deleteSailing($eventId, $sailingId);

        return $this->deletedResponse();
    }

    public function confirm(int $eventId, int $sailingId): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->service->confirmSailing($eventId, $sailingId);

        return $this->noContentResponse();
    }

    public function cancelNow(int $eventId, int $sailingId): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->service->cancelSailing($eventId, $sailingId);

        return $this->noContentResponse();
    }

    public function refundWindow(int $eventId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse([
            'refund_window_hours' => $this->service->refundWindow($eventId),
            'ferry_change_cutoff_hours' => $this->service->changeCutoff($eventId),
        ]);
    }

    public function updateRefundWindow(int $eventId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->service->saveRefundWindow($eventId, $request->all()));
    }

    private function redact(array $sailing): array
    {
        return (new FerrySailingResource($sailing))->resolve();
    }

    private function validatePricePermission(Request $request): void
    {
        if ($request->exists('price') && $this->isWithheldFromCurrentUser(Permission::VIEW_FINANCIALS)) {
            throw ValidationException::withMessages(['price' => __('validation.prohibited', ['attribute' => 'price'])]);
        }
    }
}
