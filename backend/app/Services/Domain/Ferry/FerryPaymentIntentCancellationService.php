<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\Repository\Interfaces\StripePaymentsRepositoryInterface;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;

class FerryPaymentIntentCancellationService
{
    public function __construct(
        private readonly StripePaymentsRepositoryInterface $payments,
        private readonly StripeClientFactory $clients,
    ) {}

    public function cancelForOrder(int $orderId): void
    {
        foreach ($this->payments->findWhere(['order_id' => $orderId]) as $payment) {
            $client = $this->clients->createForPlatform($payment->getStripePlatformEnum());
            $options = $payment->getConnectedAccountId() ? ['stripe_account' => $payment->getConnectedAccountId()] : [];
            try {
                $intent = $client->paymentIntents->retrieve($payment->getPaymentIntentId(), [], $options);
                if ($intent->status !== PaymentIntent::STATUS_CANCELED) {
                    $intent = $client->paymentIntents->cancel(
                        $payment->getPaymentIntentId(),
                        ['cancellation_reason' => 'requested_by_customer'],
                        $options,
                    );
                }
                if ($intent->status !== PaymentIntent::STATUS_CANCELED) {
                    throw ValidationException::withMessages(['order' => __('The payment is already being processed. Please start a new order.')]);
                }
            } catch (ApiErrorException) {
                throw ValidationException::withMessages(['order' => __('The payment is already being processed. Please start a new order.')]);
            }
            $this->payments->deleteById($payment->getId());
        }
    }
}
