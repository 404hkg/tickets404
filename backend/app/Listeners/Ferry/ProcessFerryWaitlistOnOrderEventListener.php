<?php

namespace HiEvents\Listeners\Ferry;

use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use Illuminate\Support\Facades\DB;

class ProcessFerryWaitlistOnOrderEventListener
{
    public function __construct(private readonly FerryCheckoutService $checkout) {}

    public function handle(OrderEvent $event): void
    {
        if (! in_array($event->type, [DomainEventType::ORDER_CANCELLED, DomainEventType::ORDER_REFUNDED], true)) {
            return;
        }

        $eventId = DB::table('orders')->where('id', $event->orderId)->value('event_id');
        if ($eventId !== null) {
            $this->checkout->releaseInactiveBookings((int) $eventId);
        }
    }
}
