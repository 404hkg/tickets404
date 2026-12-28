<?php

namespace HiEvents\Http\Actions\Orders\Public;

use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Request\Order\SubmitPaymentProofRequest;
use HiEvents\Resources\Order\OrderResourcePublic;
use HiEvents\Services\Application\Handlers\Order\Public\SubmitPaymentProofPublicHandler;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class SubmitPaymentProofActionPublic extends BaseAction
{
    public function __construct(private readonly SubmitPaymentProofPublicHandler $handler) {}

    public function __invoke(SubmitPaymentProofRequest $request, int $eventId, string $orderShortId): JsonResponse
    {
        try {
            $order = $this->handler->handle(
                eventId: $eventId,
                orderShortId: $orderShortId,
                proofToken: $request->validated('proof_token'),
                method: $request->validated('method'),
                file: $request->file('file'),
                reference: $request->validated('reference'),
                note: $request->validated('note'),
            );
        } catch (ResourceNotFoundException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ResourceConflictException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return $this->resourceResponse(OrderResourcePublic::class, $order);
    }
}
