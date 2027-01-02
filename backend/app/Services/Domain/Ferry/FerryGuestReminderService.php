<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Helper\Url;
use HiEvents\Mail\Ferry\FerryGuestDetailsReminderMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderOwnerAccessTokenService;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\DB;

class FerryGuestReminderService
{
    private const REMINDER_HOURS = 48;

    private const MIN_HOURS_BEFORE_CUTOFF = 24;

    public function __construct(
        private readonly FerryBookingRepository $bookingRepository,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderOwnerAccessTokenService $ownerAccessTokenService,
        private readonly Mailer $mailer,
    ) {}

    public function sendDueReminders(): void
    {
        DB::table('event_ferry_sailings')
            ->whereNull('deleted_at')
            ->where('departs_at', '>=', now()->subDay())
            ->distinct()
            ->pluck('event_id')
            ->each(fn ($eventId) => $this->remindBuyers((int) $eventId));
    }

    private function remindBuyers(int $eventId): void
    {
        $orders = $this->bookingRepository->activeBookings($eventId)
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->join('events', 'events.id', '=', 'attendee_ferry_bookings.event_id')
            ->join('event_settings', 'event_settings.event_id', '=', 'attendee_ferry_bookings.event_id')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
            ->whereNull('events.deleted_at')
            ->where('event_settings.allow_attendee_self_edit', true)
            ->where('orders.status', OrderStatus::COMPLETED->name)
            ->whereNull('orders.ferry_guest_reminder_sent_at')
            ->where('attendees.status', AttendeeStatus::ACTIVE->name)
            ->whereRaw('lower(attendees.email) = lower(orders.email)')
            ->get([
                'attendee_ferry_bookings.order_id',
                'attendee_ferry_bookings.attendee_id',
                'event_ferry_sailings.departs_at',
                'event_ferry_sailings.change_cutoff_hours',
                'event_ferry_sailings.manifest_locked',
                'events.timezone',
                'events.ferry_change_cutoff_hours',
                'orders.short_id',
                'orders.email',
                'orders.locale',
            ])
            ->groupBy('order_id')
            ->filter(function ($bookings) {
                $attendees = $bookings->groupBy('attendee_id');
                $editable = $attendees->reject(fn ($sailings) => $sailings->contains(
                    fn (object $sailing) => FerryDeparture::isClosedToChanges($sailing, $sailing)
                ));

                return $attendees->count() > 1 && $editable->flatten(1)->contains(
                    fn (object $sailing) => FerryDeparture::departsWithin(
                        $sailing,
                        $sailing->timezone ?: 'UTC',
                        max(self::REMINDER_HOURS, FerryDeparture::changeCutoffHours($sailing, $sailing) + self::MIN_HOURS_BEFORE_CUTOFF),
                    )
                );
            });

        if ($orders->isEmpty()) {
            return;
        }

        $event = $this->eventRepository
            ->loadRelation(new Relationship(EventSettingDomainObject::class))
            ->findById($eventId);

        foreach ($orders as $orderId => $bookings) {
            $claimed = DB::table('orders')
                ->where('id', $orderId)
                ->whereNull('ferry_guest_reminder_sent_at')
                ->update(['ferry_guest_reminder_sent_at' => now()]);

            if ($claimed === 0) {
                continue;
            }

            $order = $bookings->first();
            $orderDomainObject = $this->orderRepository->findById((int) $orderId);
            if ($orderDomainObject === null) {
                continue;
            }

            $this->mailer->to($order->email)->locale($order->locale)->send(new FerryGuestDetailsReminderMail(
                event: $event,
                orderUrl: sprintf(Url::getFrontEndUrlFromConfig(Url::ORDER_SUMMARY, [
                    'owner_access_token' => $this->ownerAccessTokenService->tokenFor($orderDomainObject),
                ]),
                    $eventId,
                    $order->short_id,
                ),
            ));
        }
    }
}
