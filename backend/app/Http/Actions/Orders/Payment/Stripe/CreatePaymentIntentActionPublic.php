<?php

namespace HiEvents\Http\Actions\Orders\Payment\Stripe;

use HiEvents\Exceptions\Stripe\CreatePaymentIntentFailedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Order\Payment\Stripe\CreatePaymentIntentHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CreatePaymentIntentActionPublic extends BaseAction
{
    public function __construct(
        private readonly CreatePaymentIntentHandler $createPaymentIntentHandler,
    ) {}

    public function __invoke(Request $request, int $eventId, string $orderShortId): JsonResponse
    {
        $request->validate(['refund_policy_acknowledged' => ['sometimes', 'boolean']]);
        try {
            $createIntent = $this->createPaymentIntentHandler->handle($orderShortId, $eventId, $request->boolean('refund_policy_acknowledged'));
        } catch (CreatePaymentIntentFailedException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->jsonResponse([
            /** @var string */
            'client_secret' => $createIntent->clientSecret,
            'account_id' => $createIntent->accountId,
            'public_key' => $createIntent->publicKey,
            'stripe_platform' => $createIntent->stripePlatform?->value,
        ]);
    }
}
