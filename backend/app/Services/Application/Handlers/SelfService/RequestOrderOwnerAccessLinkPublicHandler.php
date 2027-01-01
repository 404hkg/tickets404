<?php

namespace HiEvents\Services\Application\Handlers\SelfService;

use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\SelfService\SelfServiceResendEmailService;

class RequestOrderOwnerAccessLinkPublicHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SelfServiceResendEmailService $resendEmailService,
    ) {}

    public function handle(int $eventId, string $orderShortId, string $ipAddress, ?string $userAgent): void
    {
        $order = $this->orderRepository->findFirstWhere([
            'event_id' => $eventId,
            'short_id' => $orderShortId,
        ]);

        if ($order === null || $order->getEmail() === null) {
            return;
        }

        $this->resendEmailService->resendOrderConfirmation(
            orderId: $order->getId(),
            eventId: $eventId,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }
}
