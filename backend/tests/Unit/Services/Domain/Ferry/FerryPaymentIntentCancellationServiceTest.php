<?php

namespace Tests\Unit\Services\Domain\Ferry;

use HiEvents\DomainObjects\StripePaymentDomainObject;
use HiEvents\Repository\Interfaces\StripePaymentsRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use Illuminate\Validation\ValidationException;
use Mockery;
use Stripe\PaymentIntent;
use Stripe\Service\PaymentIntentService;
use Stripe\StripeClient;
use Tests\TestCase;

class FerryPaymentIntentCancellationServiceTest extends TestCase
{
    public function test_existing_intent_is_cancelled_before_removing_payment_record(): void
    {
        $payment = (new StripePaymentDomainObject)->setId(1)->setPaymentIntentId('pi_test')->setConnectedAccountId('acct_test');
        $intents = Mockery::mock(PaymentIntentService::class);
        $intents->shouldReceive('retrieve')->once()->with('pi_test', [], ['stripe_account' => 'acct_test'])->andReturn(PaymentIntent::constructFrom([
            'status' => PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
        ]));
        $intents->shouldReceive('cancel')->once()->with('pi_test', ['cancellation_reason' => 'requested_by_customer'], ['stripe_account' => 'acct_test'])->andReturn(PaymentIntent::constructFrom([
            'status' => PaymentIntent::STATUS_CANCELED,
        ]));
        $client = Mockery::mock(StripeClient::class);
        $client->paymentIntents = $intents;
        $factory = Mockery::mock(StripeClientFactory::class);
        $factory->shouldReceive('createForPlatform')->andReturn($client);
        $payments = Mockery::mock(StripePaymentsRepositoryInterface::class);
        $payments->shouldReceive('findWhere')->with(['order_id' => 1])->andReturn(collect([$payment]));
        $payments->shouldReceive('deleteById')->once()->with(1)->andReturnTrue();

        (new FerryPaymentIntentCancellationService($payments, $factory))->cancelForOrder(1);
        $this->assertTrue(true);
    }

    public function test_processing_intent_cannot_be_replaced(): void
    {
        $payment = (new StripePaymentDomainObject)->setId(1)->setPaymentIntentId('pi_test');
        $intents = Mockery::mock(PaymentIntentService::class);
        $intents->shouldReceive('retrieve')->andReturn(PaymentIntent::constructFrom(['status' => PaymentIntent::STATUS_PROCESSING]));
        $intents->shouldReceive('cancel')->andReturn(PaymentIntent::constructFrom(['status' => PaymentIntent::STATUS_PROCESSING]));
        $client = Mockery::mock(StripeClient::class);
        $client->paymentIntents = $intents;
        $factory = Mockery::mock(StripeClientFactory::class);
        $factory->shouldReceive('createForPlatform')->andReturn($client);
        $payments = Mockery::mock(StripePaymentsRepositoryInterface::class);
        $payments->shouldReceive('findWhere')->andReturn(collect([$payment]));
        $payments->shouldNotReceive('deleteById');

        $this->expectException(ValidationException::class);
        (new FerryPaymentIntentCancellationService($payments, $factory))->cancelForOrder(1);
    }
}
