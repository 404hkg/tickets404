<?php

namespace HiEvents\Services\Domain\Order;

use HiEvents\DomainObjects\Enums\OrderCheckoutAccess;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Services\Domain\Order\PaymentLink\OrderCheckoutAccessService;

class OrderOwnerAuthorizationService
{
    public function __construct(
        private readonly OrderCheckoutAccessService $checkoutAccessService,
        private readonly OrderOwnerAccessTokenService $ownerAccessTokenService,
    ) {}

    public function allows(OrderDomainObject $order, ?string $ownerAccessToken): bool
    {
        return $this->checkoutAccessService->resolve($order) === OrderCheckoutAccess::OWNER
            || $this->ownerAccessTokenService->isValid($order, $ownerAccessToken);
    }

    public function authorize(OrderDomainObject $order, ?string $ownerAccessToken): void
    {
        if (! $this->allows($order, $ownerAccessToken)) {
            throw new UnauthorizedException(__('Sorry, we could not verify your session. Please request a new order access link.'));
        }
    }
}
