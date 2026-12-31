<?php

namespace Tests\Unit\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\AccountDomainObject;
use HiEvents\DomainObjects\Enums\OrderCheckoutAccess;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\DomainObjects\StripePaymentDomainObject;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Interfaces\AccountRepositoryInterface;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\Interfaces\OrganizerRepositoryInterface;
use HiEvents\Repository\Interfaces\StripeCustomerRepositoryInterface;
use HiEvents\Repository\Interfaces\StripePaymentsRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\Payment\Stripe\CreatePaymentIntentHandler;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Domain\Order\OrderApplicationFeeCalculationService;
use HiEvents\Services\Domain\Order\OrderPaymentMethodPricingService;
use HiEvents\Services\Domain\Order\PaymentLink\OrderCheckoutAccessService;
use HiEvents\Services\Domain\Order\RefundPolicyAcknowledgementService;
use HiEvents\Services\Domain\Payment\Stripe\DTOs\CreatePaymentIntentResponseDTO;
use HiEvents\Services\Domain\Payment\Stripe\StripePaymentIntentCreationService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use HiEvents\Services\Infrastructure\Stripe\StripeConfigurationService;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Psr\Log\NullLogger;
use Stripe\PaymentIntent;
use Stripe\Service\PaymentIntentService;
use Stripe\StripeClient;
use Tests\TestCase;

class CreatePaymentIntentRecoveryTest extends TestCase
{
    public function test_acknowledgement_is_checked_before_an_existing_intent_can_be_reused(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $order = (new OrderDomainObject)->setId(1)->setEventId(2)->setShortId('ord_test')
            ->setStatus(OrderStatus::RESERVED->name)->setReservedUntil(now()->addHour()->toDateTimeString())
            ->setStripePayment((new StripePaymentDomainObject)->setId(3)->setPaymentIntentId('pi_existing'));
        $orders = Mockery::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('loadRelation')->andReturnSelf();
        $orders->shouldReceive('findByShortId')->andReturn($order);
        $access = Mockery::mock(OrderCheckoutAccessService::class);
        $access->shouldReceive('resolve')->with($order)->andReturn(OrderCheckoutAccess::PAYMENT_LINK);
        $locks = Mockery::mock(TransactionLockService::class);
        $locks->shouldReceive('lockOrder')->once();
        $settings = Mockery::mock(EventSettingsRepositoryInterface::class);
        $settings->shouldReceive('findFirstWhere')->andReturn(
            (new EventSettingDomainObject)->setPaymentProviders([PaymentProviders::STRIPE->value])
        );
        $policy = Mockery::mock(RefundPolicyAcknowledgementService::class);
        $policy->shouldReceive('accept')->once()->with($order, false)
            ->andThrow(ValidationException::withMessages(['refund_policy_acknowledged' => 'Required']));
        $pricing = Mockery::mock(OrderPaymentMethodPricingService::class);
        $pricing->shouldNotReceive('reprice');
        $stripe = Mockery::mock(StripePaymentIntentCreationService::class);
        $stripe->shouldNotReceive('retrievePaymentIntentClientSecretWithClient');
        $handler = new CreatePaymentIntentHandler(
            $orders, $stripe, $access, Mockery::mock(StripePaymentsRepositoryInterface::class),
            Mockery::mock(AccountRepositoryInterface::class), Mockery::mock(OrganizerRepositoryInterface::class),
            Mockery::mock(StripeClientFactory::class), Mockery::mock(StripeConfigurationService::class),
            Mockery::mock(FerryCheckoutService::class), $locks, $pricing,
            Mockery::mock(FerryPaymentIntentCancellationService::class), $settings, $policy,
        );

        $this->expectException(ValidationException::class);
        $handler->handle('ord_test', 2);
    }

    public function test_replaces_cancelled_reselection_intent_left_by_rolled_back_transaction(): void
    {
        $result = $this->handleExistingIntent(PaymentIntent::STATUS_CANCELED);

        $this->assertSame('pi_new', $result->paymentIntentId);
        $this->assertSame('new_secret', $result->clientSecret);
    }

    public function test_does_not_remove_or_replace_a_succeeded_payment(): void
    {
        $result = $this->handleExistingIntent(PaymentIntent::STATUS_SUCCEEDED);

        $this->assertSame('pi_old', $result->paymentIntentId);
        $this->assertSame('old_secret', $result->clientSecret);
    }

    public function test_rejects_stripe_intent_creation_when_event_only_enables_offline_payments(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());

        $order = (new OrderDomainObject)->setId(1)->setEventId(2)->setShortId('ord_test')
            ->setStatus(OrderStatus::RESERVED->name)->setReservedUntil(now()->addHour()->toDateTimeString());
        $orders = Mockery::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('loadRelation')->andReturnSelf();
        $orders->shouldReceive('findByShortId')->with('ord_test')->andReturn($order);
        $access = Mockery::mock(OrderCheckoutAccessService::class);
        $access->shouldReceive('resolve')->with($order)->andReturn(OrderCheckoutAccess::OWNER);
        $locks = Mockery::mock(TransactionLockService::class);
        $locks->shouldReceive('lockOrder')->once()->with('ord_test');
        $eventSettings = Mockery::mock(EventSettingsRepositoryInterface::class);
        $eventSettings->shouldReceive('findFirstWhere')->with(['event_id' => 2])
            ->andReturn((new EventSettingDomainObject)->setPaymentProviders([PaymentProviders::OFFLINE->value]));
        $pricing = Mockery::mock(OrderPaymentMethodPricingService::class);
        $pricing->shouldNotReceive('reprice');
        $paymentIntents = Mockery::mock(StripePaymentIntentCreationService::class);
        $paymentIntents->shouldNotReceive('createPaymentIntentWithClient');

        $handler = new CreatePaymentIntentHandler(
            orderRepository: $orders,
            stripePaymentService: $paymentIntents,
            checkoutAccessService: $access,
            stripePaymentsRepository: Mockery::mock(StripePaymentsRepositoryInterface::class),
            accountRepository: Mockery::mock(AccountRepositoryInterface::class),
            organizerRepository: Mockery::mock(OrganizerRepositoryInterface::class),
            stripeClientFactory: Mockery::mock(StripeClientFactory::class),
            stripeConfigurationService: Mockery::mock(StripeConfigurationService::class),
            ferryCheckoutService: Mockery::mock(FerryCheckoutService::class),
            transactionLockService: $locks,
            pricingService: $pricing,
            paymentIntentCancellationService: Mockery::mock(FerryPaymentIntentCancellationService::class),
            eventSettingsRepository: $eventSettings,
            refundPolicyAcknowledgementService: Mockery::mock(RefundPolicyAcknowledgementService::class),
        );

        $this->expectException(UnauthorizedException::class);

        $handler->handle('ord_test');
    }

    private function handleExistingIntent(string $status): CreatePaymentIntentResponseDTO
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $locks = Mockery::mock(TransactionLockService::class);
        $locks->shouldReceive('lockOrder')->once()->with('ord_test');

        $payment = (new StripePaymentDomainObject)->setId(3)->setPaymentIntentId('pi_old');
        $order = (new OrderDomainObject)->setId(1)->setEventId(2)->setShortId('ord_test')
            ->setStatus(OrderStatus::RESERVED->name)->setReservedUntil(now()->addHour()->toDateTimeString())
            ->setCurrency('USD')->setTotalGross(20)->setStripePayment($payment)
            ->setEvent((new EventDomainObject)->setOrganizerId(4)->setTitle('Event'))
            ->setOrderItems(collect([(new OrderItemDomainObject)->setQuantity(1)]));
        $orders = Mockery::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('loadRelation')->andReturnSelf();
        $orders->shouldReceive('findByShortId')->with('ord_test')->andReturn($order);
        $access = Mockery::mock(OrderCheckoutAccessService::class);
        $access->shouldReceive('resolve')->andReturn(OrderCheckoutAccess::OWNER);
        $ferries = Mockery::mock(FerryCheckoutService::class);
        $ferries->shouldReceive('assertCheckoutRequirementsMet')->once()->with($order);
        $ferries->shouldReceive('hasBookings')->once()->with(1)->andReturnTrue();
        $accounts = Mockery::mock(AccountRepositoryInterface::class);
        $accounts->shouldReceive('findByEventId')->with(2)->andReturn(new AccountDomainObject);
        $organizers = Mockery::mock(OrganizerRepositoryInterface::class);
        $organizers->shouldReceive('loadRelation')->andReturnSelf();
        $organizers->shouldReceive('findById')->with(4)->andReturn(new OrganizerDomainObject);
        $configuration = Mockery::mock(StripeConfigurationService::class);
        $configuration->shouldReceive('getPrimaryPlatform')->andReturnNull();
        $configuration->shouldReceive('getPublicKey')->andReturn('pk_test');
        $intents = Mockery::mock(PaymentIntentService::class);
        $intents->shouldReceive('retrieve')->once()->andReturn(PaymentIntent::constructFrom([
            'id' => 'pi_old', 'status' => $status, 'cancellation_reason' => 'requested_by_customer',
            'amount' => 2000, 'currency' => 'usd', 'client_secret' => 'old_secret',
        ]));
        $client = Mockery::mock(StripeClient::class);
        $client->paymentIntents = $intents;
        $factory = Mockery::mock(StripeClientFactory::class);
        $factory->shouldReceive('createForPlatform')->andReturn($client);
        $stripeService = Mockery::mock(StripePaymentIntentCreationService::class, [
            new NullLogger,
            new Repository([]),
            Mockery::mock(StripeCustomerRepositoryInterface::class),
            Mockery::mock(DatabaseManager::class),
            Mockery::mock(OrderApplicationFeeCalculationService::class),
        ])->makePartial();
        $pricing = Mockery::mock(OrderPaymentMethodPricingService::class);
        $pricing->shouldReceive('reprice')->once()->with($order, PaymentProviders::STRIPE)->andReturnFalse();
        $eventSettings = Mockery::mock(EventSettingsRepositoryInterface::class);
        $eventSettings->shouldReceive('findFirstWhere')->with(['event_id' => 2])
            ->andReturn((new EventSettingDomainObject)->setPaymentProviders([PaymentProviders::STRIPE->value]));
        $payments = Mockery::mock(StripePaymentsRepositoryInterface::class);
        if ($status === PaymentIntent::STATUS_CANCELED) {
            $payments->shouldReceive('deleteById')->once()->with(3)->andReturnTrue();
            $stripeService->shouldReceive('createPaymentIntentWithClient')->once()
                ->andReturn(new CreatePaymentIntentResponseDTO(paymentIntentId: 'pi_new', clientSecret: 'new_secret'));
            $payments->shouldReceive('create')->once();
        } else {
            $payments->shouldNotReceive('deleteById');
            $stripeService->shouldNotReceive('createPaymentIntentWithClient');
            $payments->shouldNotReceive('create');
        }

        return (new CreatePaymentIntentHandler(
            $orders, $stripeService, $access, $payments, $accounts, $organizers,
            $factory, $configuration, $ferries, $locks, $pricing,
            Mockery::mock(FerryPaymentIntentCancellationService::class), $eventSettings,
            Mockery::mock(RefundPolicyAcknowledgementService::class)->shouldIgnoreMissing(),
        ))->handle('ord_test');
    }
}
