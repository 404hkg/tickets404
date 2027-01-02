<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;
use HiEvents\Repository\FerryBookingRepository;
use Illuminate\Support\Facades\DB;

class FerryTicketDetailsService
{
    public function __construct(private readonly FerryBookingRepository $bookingRepository) {}

    public function forAttendee(int $eventId, int $attendeeId): array
    {
        return $this->forAttendees($eventId, [$attendeeId])[$attendeeId] ?? [];
    }

    public function forAttendees(int $eventId, array $attendeeIds): array
    {
        if ($attendeeIds === []) {
            return [];
        }

        $timezone = DB::table('events')->where('id', $eventId)->value('timezone') ?? 'UTC';
        $priceVariation = DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.event_id', $eventId)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->whereNull('event_ferry_piers.deleted_at')
            ->where('event_ferry_sailings.is_hidden', false)
            ->whereIn('event_ferry_sailings.confirmation_status', ['CONFIRMED', 'PROVISIONAL'])
            ->select('event_ferry_sailings.direction')
            ->selectRaw('MIN(event_ferry_sailings.price) as min_price, MAX(event_ferry_sailings.price) as max_price')
            ->groupBy('event_ferry_sailings.direction')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->direction => (float) $row->min_price !== (float) $row->max_price]);

        return $this->bookingRepository->activeBookings($eventId)
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->whereIn('attendee_ferry_bookings.attendee_id', $attendeeIds)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->orderByRaw("CASE WHEN attendee_ferry_bookings.direction = 'OUTBOUND' THEN 0 ELSE 1 END")
            ->orderBy('attendee_ferry_bookings.id')
            ->get([
                'attendee_ferry_bookings.attendee_id',
                'attendee_ferry_bookings.direction',
                'attendee_ferry_bookings.ferry_sailing_id',
                'attendee_ferry_bookings.price',
                'event_ferry_sailings.departs_at',
                'event_ferry_sailings.arrives_at',
                'event_ferry_sailings.arrival_label',
                'event_ferry_sailings.boat_name',
                'event_ferry_sailings.description',
                'event_ferry_piers.name as pier_name',
                'event_ferry_piers.symbol as pier_symbol',
                'event_ferry_piers.colour as pier_colour',
                'event_ferry_piers.is_tbc as pier_is_tbc',
                'event_ferry_piers.short_description as pier_short_description',
            ])
            ->groupBy('attendee_id')
            ->map(fn ($bookings) => $bookings->map(fn ($booking) => [
                'direction' => $booking->direction,
                'sailing_id' => (int) $booking->ferry_sailing_id,
                'price' => (float) $booking->price,
                'show_price' => $priceVariation->get($booking->direction, false),
                'departure_pier' => [
                    'name' => $booking->pier_name,
                    'symbol' => $booking->pier_symbol,
                    'colour' => $booking->pier_colour,
                    'is_tbc' => filter_var($booking->pier_is_tbc, FILTER_VALIDATE_BOOLEAN),
                    'short_description' => $booking->pier_short_description,
                ],
                'departs_at' => $this->formatDate($booking->departs_at, $timezone),
                'arrives_at' => $booking->arrives_at === null ? null : $this->formatDate($booking->arrives_at, $timezone),
                'arrival_label' => $booking->arrival_label,
                'boat_name' => $booking->boat_name,
                'description' => $booking->description,
            ])->values()->all())
            ->all();
    }

    public function communityRuleReminders(int $eventId): array
    {
        $enabled = DB::table('event_community_rule_settings')
            ->where('event_id', $eventId)
            ->value('is_enabled');

        if (! filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            return [];
        }

        return DB::table('event_community_rules')
            ->where('event_id', $eventId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'title', 'short_reminder'])
            ->map(fn ($rule) => [
                'id' => (int) $rule->id,
                'title' => $rule->title,
                'short_reminder' => $rule->short_reminder,
            ])
            ->all();
    }

    private function formatDate(string $date, string $timezone): string
    {
        return Carbon::parse($date, $timezone)->setTimezone($timezone)->toIso8601String();
    }
}
