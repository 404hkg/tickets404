<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Services\Domain\Ferry\FerrySelfServiceChangeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerrySelfServiceConcurrencyTest extends TestCase
{
    use InsertsRecurringEventRows;

    public function test_two_orders_cannot_take_the_last_public_seat(): void
    {
        if (! function_exists('pcntl_fork') || DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires pcntl and PostgreSQL.');
        }

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $occurrence = $this->insertOccurrence(daysAhead: 30);
        $product = $this->insertProduct();
        $price = $this->insertPrice($product, null);
        $pier = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Pier', 'colour' => '#000000', 'symbol' => 'C',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $source = $this->sailing($pier, 10, 48);
        $target = $this->sailing($pier, 1, 72);
        $requests = [];
        foreach (['first', 'second'] as $name) {
            $order = $this->insertOrder('COMPLETED');
            $email = $name.'-'.uniqid().'@example.test';
            DB::table('orders')->where('id', $order)->update(['email' => $email, 'payment_status' => 'PAYMENT_RECEIVED']);
            $this->insertAttendee($order, $product, $price, $occurrence);
            $attendee = DB::table('attendees')->where('order_id', $order)->first();
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId, 'order_id' => $order, 'attendee_id' => $attendee->id,
                'direction' => 'OUTBOUND', 'ferry_sailing_id' => $source, 'price' => 0,
                'status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $requests[] = [$email, DB::table('orders')->where('id', $order)->value('short_id'), $attendee->short_id];
        }

        Mail::fake();
        DB::disconnect();
        $children = [];
        try {
            foreach ($requests as [$email, $orderShortId, $attendeeShortId]) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($sockets[0]);
                    DB::purge();
                    fread($sockets[1], 1);
                    try {
                        app(FerrySelfServiceChangeService::class)->change($email, $orderShortId, $target, [$attendeeShortId]);
                        fwrite($sockets[1], 'success');
                    } catch (ValidationException) {
                        fwrite($sockets[1], 'full');
                    } catch (\Throwable) {
                        fwrite($sockets[1], 'error');
                    }
                    fclose($sockets[1]);
                    exit(0);
                }
                fclose($sockets[1]);
                $children[] = [$pid, $sockets[0]];
            }
            foreach ($children as [, $socket]) {
                fwrite($socket, 'x');
            }
            $results = [];
            foreach ($children as [$pid, $socket]) {
                $results[] = stream_get_contents($socket);
                fclose($socket);
                pcntl_waitpid($pid, $status);
            }
            sort($results);
            $this->assertSame(['full', 'success'], $results);
            $this->assertSame(1, DB::table('attendee_ferry_bookings')->where('ferry_sailing_id', $target)->count());
        } finally {
            DB::table('orders')->where('event_id', $this->eventId)->delete();
            DB::table('events')->where('id', $this->eventId)->delete();
            DB::table('organizers')->where('id', $this->organizerId)->delete();
            DB::table('account_users')->where('account_id', $this->accountId)->delete();
            DB::table('accounts')->where('id', $this->accountId)->delete();
            DB::table('users')->where('id', $this->userId)->delete();
        }
    }

    private function sailing(int $pierId, int $capacity, int $hoursAhead): int
    {
        return DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'departure_pier_id' => $pierId, 'direction' => 'OUTBOUND',
            'departs_at' => now()->addHours($hoursAhead), 'capacity' => $capacity,
            'confirmation_status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
