<?php

namespace HiEvents\Http\Actions\CommunityRules;

use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as ApiResponse;
use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Services\Application\Handlers\CommunityRules\CommunityRulesHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

#[RequiresPermission(Permission::EDIT)]
class CommunityRulesAction extends BaseAction
{
    private const RULE_RESPONSE = 'array{data: array{id: int, title: string, body: string, short_reminder: string, confirmation_phrase: string|null, quiz_question: string|null, quiz_options: list<string>|null, quiz_correct_answer: int|null, is_group_only: bool, is_active: bool, sort_order: int, version: int}}';

    private const SETTINGS_RESPONSE = 'array{data: array{is_enabled: bool, confirmation_phrase: string, phrase_mode: "SINGLE"|"PER_RULE", rules_version: int}}';

    public function __construct(private readonly CommunityRulesHandler $handler) {}

    #[ApiResponse(type: 'array{data: array{settings: array{is_enabled: bool, confirmation_phrase: string, phrase_mode: "SINGLE"|"PER_RULE", rules_version: int}, rules: list<array{id: int, title: string, body: string, short_reminder: string, confirmation_phrase: string|null, quiz_question: string|null, quiz_options: list<string>|null, quiz_correct_answer: int|null, is_group_only: bool, is_active: bool, sort_order: int, version: int}>}}')]
    public function index(int $eventId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->handler->get($eventId), wrapInData: true);
    }

    #[BodyParameter('is_enabled', required: true, type: 'bool')]
    #[BodyParameter('confirmation_phrase', required: true, type: 'string')]
    #[BodyParameter('phrase_mode', description: 'SINGLE or PER_RULE', type: 'string')]
    #[ApiResponse(type: self::SETTINGS_RESPONSE)]
    public function settings(int $eventId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->handler->saveSettings($eventId, $request->all()), wrapInData: true);
    }

    #[BodyParameter('title', required: true, type: 'string')]
    #[BodyParameter('body', required: true, type: 'string')]
    #[BodyParameter('short_reminder', required: true, type: 'string')]
    #[BodyParameter('confirmation_phrase', type: 'string|null')]
    #[BodyParameter('quiz_question', description: 'Optional multiple-choice question, up to 500 characters.', type: 'string|null')]
    #[BodyParameter('quiz_options', description: 'Two to four unique answer options, each up to 120 characters.', type: 'list<string>|null')]
    #[BodyParameter('quiz_correct_answer', description: 'Zero-based index of the correct option.', type: 'int|null')]
    #[BodyParameter('is_group_only', type: 'bool')]
    #[BodyParameter('is_active', type: 'bool')]
    #[BodyParameter('sort_order', type: 'int')]
    #[ApiResponse(status: 201, type: self::RULE_RESPONSE)]
    public function create(int $eventId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->handler->saveRule($eventId, $request->all()), 201, true);
    }

    #[BodyParameter('title', required: true, type: 'string')]
    #[BodyParameter('body', required: true, type: 'string')]
    #[BodyParameter('short_reminder', required: true, type: 'string')]
    #[BodyParameter('confirmation_phrase', type: 'string|null')]
    #[BodyParameter('quiz_question', description: 'Optional multiple-choice question, up to 500 characters.', type: 'string|null')]
    #[BodyParameter('quiz_options', description: 'Two to four unique answer options, each up to 120 characters.', type: 'list<string>|null')]
    #[BodyParameter('quiz_correct_answer', description: 'Zero-based index of the correct option.', type: 'int|null')]
    #[BodyParameter('is_group_only', type: 'bool')]
    #[BodyParameter('is_active', type: 'bool')]
    #[BodyParameter('sort_order', type: 'int')]
    #[ApiResponse(type: self::RULE_RESPONSE)]
    public function update(int $eventId, int $ruleId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->handler->saveRule($eventId, $request->all(), $ruleId), wrapInData: true);
    }

    public function delete(int $eventId, int $ruleId): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->handler->deleteRule($eventId, $ruleId);

        return $this->deletedResponse();
    }

    #[BodyParameter('rule_ids', required: true, type: 'list<int>')]
    public function reorder(int $eventId, Request $request): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->handler->reorder($eventId, $request->all());

        return $this->noContentResponse();
    }

    #[BodyParameter('source_event_id', required: true, type: 'int')]
    public function copy(int $eventId, Request $request): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $data = Validator::make($request->all(), [
            'source_event_id' => ['required', 'integer', 'min:1', 'not_in:'.$eventId],
        ])->validate();
        $this->isActionAuthorized((int) $data['source_event_id'], EventDomainObject::class);
        $this->handler->copy((int) $data['source_event_id'], $eventId);

        return $this->noContentResponse();
    }
}
