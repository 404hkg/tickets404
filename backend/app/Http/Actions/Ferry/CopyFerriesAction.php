<?php

namespace HiEvents\Http\Actions\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

#[RequiresPermission(Permission::EDIT)]
class CopyFerriesAction extends BaseAction
{
    public function __construct(private readonly FerryHandler $service) {}

    public function __invoke(int $eventId, Request $request): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $data = Validator::make($request->all(), [
            'source_event_id' => ['required', 'integer', 'not_in:'.$eventId],
            'days_shift' => ['required', 'integer', 'between:-36500,36500'],
        ])->validate();
        $this->isActionAuthorized((int) $data['source_event_id'], EventDomainObject::class);
        $this->service->copy((int) $data['source_event_id'], $eventId, (int) $data['days_shift']);

        return $this->noContentResponse();
    }
}
