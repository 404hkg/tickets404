<?php

namespace HiEvents\Http\Actions\Ferry;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

#[RequiresPermission(Permission::EDIT)]
class FerryPierAction extends BaseAction
{
    public function __construct(private readonly FerryHandler $service) {}

    public function index(int $eventId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->service->piers($eventId), wrapInData: true);
    }

    public function create(int $eventId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->service->savePier($eventId, $request->all()), 201, true);
    }

    public function show(int $eventId, int $pierId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->service->pier($eventId, $pierId), wrapInData: true);
    }

    public function update(int $eventId, int $pierId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->service->savePier($eventId, $request->all(), $pierId), wrapInData: true);
    }

    public function delete(int $eventId, int $pierId): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->service->deletePier($eventId, $pierId);

        return $this->deletedResponse();
    }

    public function reorder(int $eventId, Request $request): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->service->reorder($eventId, $request->all());

        return $this->noContentResponse();
    }
}
