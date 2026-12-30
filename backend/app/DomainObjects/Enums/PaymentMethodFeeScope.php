<?php

namespace HiEvents\DomainObjects\Enums;

enum PaymentMethodFeeScope: string
{
    use BaseEnum;

    case ALL = 'ALL';
    case STRIPE_ONLY = 'STRIPE_ONLY';
    case OFFLINE_ONLY = 'OFFLINE_ONLY';

    public function appliesTo(PaymentProviders $provider): bool
    {
        return match ($this) {
            self::ALL => true,
            self::STRIPE_ONLY => $provider === PaymentProviders::STRIPE,
            self::OFFLINE_ONLY => $provider === PaymentProviders::OFFLINE,
        };
    }
}
