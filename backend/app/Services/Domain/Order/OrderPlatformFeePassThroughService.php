<?php

namespace HiEvents\Services\Domain\Order;

use Brick\Money\Currency as BrickCurrency;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrganizerConfigurationDomainObject;
use HiEvents\Helper\Currency;
use HiEvents\Services\Infrastructure\CurrencyConversion\CurrencyConversionClientInterface;
use Illuminate\Config\Repository;

class OrderPlatformFeePassThroughService
{
    public const PLATFORM_FEE_ID = 0;

    public static function getPlatformFeeName(): string
    {
        return __('Platform Fee');
    }

    public function __construct(
        private readonly Repository $config,
        private readonly CurrencyConversionClientInterface $currencyConversionClient,
    ) {}

    public function isEnabled(EventSettingDomainObject $eventSettings): bool
    {
        if (! $this->config->get('app.saas_mode_enabled')) {
            return false;
        }

        return $eventSettings->getPassPlatformFeeToBuyer();
    }

    /**
     * Calculate the platform fee line item to show on the buyer's invoice.
     *
     * Uses gross-up formula: P = (fixed + total * r) / (1 - r)
     * Where r = percentage rate, P = platform fee
     *
     * This ensures that when the platform fee (P) is added to the order total,
     * the resulting Stripe application fee calculated on the new total equals P.
     * In other words: application_fee(total + P) = P
     */
    public function calculatePlatformFee(
        OrganizerConfigurationDomainObject $organizerConfiguration,
        EventSettingDomainObject $eventSettings,
        float $total,
        int $quantity,
        string $currency,
    ): float {
        $snapshot = $this->getPassThroughSnapshot($organizerConfiguration, $eventSettings, $currency);

        return $this->calculatePlatformFeeFromSnapshot($snapshot, $total, $quantity);
    }

    public function getPassThroughSnapshot(
        OrganizerConfigurationDomainObject $organizerConfiguration,
        EventSettingDomainObject $eventSettings,
        string $currency,
    ): ?array {
        if (! $this->isEnabled($eventSettings)) {
            return null;
        }

        return [
            'fixed_fee' => $this->getConvertedFixedFee($organizerConfiguration, $currency),
            'percentage_rate' => $organizerConfiguration->getPercentageApplicationFee() / 100,
        ];
    }

    public function calculatePlatformFeeFromSnapshot(?array $snapshot, float $total, int $quantity): float
    {
        if ($snapshot === null || $total <= 0) {
            return 0.0;
        }

        $fixedFee = (float) $snapshot['fixed_fee'];
        $percentageRate = (float) $snapshot['percentage_rate'];

        if ($percentageRate >= 1) {
            return Currency::round(($fixedFee * $quantity) + ($total * $percentageRate));
        }

        $totalFixedFee = $fixedFee * $quantity;
        $platformFee = ($totalFixedFee + ($total * $percentageRate)) / (1 - $percentageRate);

        return Currency::round($platformFee);
    }

    private function getConvertedFixedFee(
        OrganizerConfigurationDomainObject $organizerConfiguration,
        string $currency
    ): float {
        $baseFee = $organizerConfiguration->getFixedApplicationFee();
        $baseCurrency = $organizerConfiguration->getApplicationFeeCurrency();

        if ($currency === $baseCurrency) {
            return $baseFee;
        }

        return $this->currencyConversionClient->convert(
            fromCurrency: BrickCurrency::of($baseCurrency),
            toCurrency: BrickCurrency::of($currency),
            amount: $baseFee
        )->toFloat();
    }
}
