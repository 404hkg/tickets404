<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryRefundValidityTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    public function test_only_completed_keep_valid_refunds_preserve_active_ferry_bookings(): void
    {
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $occurrenceId = $this->insertOccurrence();
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId,
            'name' => 'Pier',
            'colour' => '#123456',
            'symbol' => 'circle',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => now()->addDay(),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => 20,
            'staff_hold' => 0,
            'price' => 0,
            'is_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $kept = $this->booking($productId, $priceId, $occurrenceId, $sailingId, 'COMPLETED', true);
        $pending = $this->booking($productId, $priceId, $occurrenceId, $sailingId, 'PENDING', true);
        $failed = $this->booking($productId, $priceId, $occurrenceId, $sailingId, 'FAILED', true);
        $legacy = $this->booking($productId, $priceId, $occurrenceId, $sailingId, null, false);

        $this->assertSame(1, app(FerryBookingRepository::class)->count($this->eventId, $sailingId));
        app(FerryCheckoutService::class)->releaseInactiveBookings($this->eventId);

        $this->assertSame('CONFIRMED', DB::table('attendee_ferry_bookings')->where('id', $kept)->value('status'));
        foreach ([$pending, $failed, $legacy] as $id) {
            $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('id', $id)->value('status'));
        }
        $this->assertSame(4, DB::table('attendee_ferry_bookings')->where('event_id', $this->eventId)->count());
    }

    private function booking(int $productId, int $priceId, int $occurrenceId, int $sailingId, ?string $requestStatus, bool $keep): int
    {
        $orderId = $this->insertOrder('COMPLETED');
        DB::table('orders')->where('id', $orderId)->update([
            'refund_status' => 'REFUNDED',
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $attendeeId = DB::table('attendees')->where('order_id', $orderId)->value('id');
        $bookingId = DB::table('attendee_ferry_bookings')->insertGetId([
            'event_id' => $this->eventId,
            'order_id' => $orderId,
            'attendee_id' => $attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $sailingId,
            'price' => 0,
            'status' => 'CONFIRMED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($requestStatus !== null) {
            DB::table('order_refund_requests')->insert([
                'order_id' => $orderId,
                'request_id' => (string) Str::uuid(),
                'payload' => '{}',
                'amount_minor' => 100,
                'status' => $requestStatus,
                'keeps_ferry_bookings' => $keep,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $bookingId;
    }
}
