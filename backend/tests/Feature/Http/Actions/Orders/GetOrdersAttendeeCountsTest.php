<?php

namespace Tests\Feature\Http\Actions\Orders;

use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class GetOrdersAttendeeCountsTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    public function test_order_list_reports_active_and_cancelled_attendees_by_order_item(): void
    {
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $occurrenceOne = $this->insertOccurrence();
        $occurrenceTwo = $this->insertOccurrence(daysAhead: 2);
        $occurrenceThree = $this->insertOccurrence(daysAhead: 3);
        $occurrenceFour = $this->insertOccurrence(daysAhead: 4);
        $ticketProductId = $this->insertProduct();
        $ticketPriceId = $this->insertPrice($ticketProductId, null);
        $generalProductId = $this->insertProduct(ProductType::GENERAL->name);
        $generalPriceId = $this->insertPrice($generalProductId, null);
        $addonProductId = $this->insertProduct(ProductType::GENERAL->name);
        DB::table('products')->where('id', $addonProductId)->update(['title' => 'Fuel for the soundsystem']);
        $addonPriceId = $this->insertPrice($addonProductId, null);

        $orderId = $this->insertOrder(OrderStatus::COMPLETED->name);
        $firstItemId = $this->insertOrderItem($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne, 2);
        $duplicateItemId = $this->insertOrderItem($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne, 2);
        $secondItemId = $this->insertOrderItem($orderId, $ticketProductId, $ticketPriceId, $occurrenceTwo, 3);
        $thirdItemId = $this->insertOrderItem($orderId, $ticketProductId, $ticketPriceId, $occurrenceThree, 1);
        $deletedOnlyItemId = $this->insertOrderItem($orderId, $ticketProductId, $ticketPriceId, $occurrenceFour, 1);
        $generalItemId = $this->insertOrderItem(
            $orderId,
            $generalProductId,
            $generalPriceId,
            $occurrenceOne,
            4,
            ProductType::GENERAL->name,
        );
        $addonItemId = $this->insertOrderItem(
            $orderId,
            $addonProductId,
            $addonPriceId,
            $occurrenceOne,
            1,
            ProductType::GENERAL->name,
        );
        DB::table('order_items')->where('id', $addonItemId)->update(['item_name' => 'Fuel for the soundsystem']);

        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne, AttendeeStatus::CANCELLED->name);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne, AttendeeStatus::CANCELLED->name, deleted: true);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceOne, AttendeeStatus::AWAITING_PAYMENT->name);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceTwo);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceTwo, AttendeeStatus::CANCELLED->name);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceTwo, AttendeeStatus::CANCELLED->name);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceThree);
        $this->insertAttendee($orderId, $ticketProductId, $ticketPriceId, $occurrenceFour, deleted: true);
        $this->insertAttendee($orderId, $addonProductId, $addonPriceId, $occurrenceOne);
        $this->insertAttendee($orderId, $generalProductId, $generalPriceId, $occurrenceOne);

        $token = JWTAuth::claims(['account_id' => $this->accountId])->fromUser(User::findOrFail($this->userId));

        $order = $this->getJson("/events/{$this->eventId}/orders", [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->json('data.0');

        $this->assertSame(5, $order['active_attendees_count']);
        $this->assertSame(3, $order['cancelled_attendees_count']);
        $this->assertNotContains($addonProductId, array_column($order['attendees'], 'product_id'));
        $attendees = $this->getJson("/events/{$this->eventId}/attendees", [
            'Authorization' => 'Bearer '.$token,
        ])->assertOk()->json('data');
        $this->assertNotContains($generalProductId, array_column($attendees, 'product_id'));
        $this->assertNotContains($addonProductId, array_column($attendees, 'product_id'));

        $items = collect($order['order_items'])->keyBy('id');
        $this->assertSame('Fuel for the soundsystem', $items[$addonItemId]['item_name']);
        $this->assertSame(1, $items[$addonItemId]['quantity']);
        $this->assertSame(1, $items[$addonItemId]['active_item_count']);
        $this->assertSame(2, $items[$firstItemId]['active_attendees_count']);
        $this->assertSame(0, $items[$firstItemId]['cancelled_attendees_count']);
        $this->assertSame(2, $items[$firstItemId]['active_item_count']);
        $this->assertSame(1, $items[$duplicateItemId]['active_attendees_count']);
        $this->assertSame(1, $items[$duplicateItemId]['cancelled_attendees_count']);
        $this->assertSame(1, $items[$duplicateItemId]['active_item_count']);
        $this->assertSame(1, $items[$secondItemId]['active_attendees_count']);
        $this->assertSame(2, $items[$secondItemId]['cancelled_attendees_count']);
        $this->assertSame(1, $items[$thirdItemId]['active_attendees_count']);
        $this->assertSame(0, $items[$thirdItemId]['cancelled_attendees_count']);
        $this->assertSame(0, $items[$deletedOnlyItemId]['active_attendees_count']);
        $this->assertSame(0, $items[$deletedOnlyItemId]['active_item_count']);
        $this->assertSame(0, $items[$deletedOnlyItemId]['cancelled_attendees_count']);
        $this->assertSame(0, $items[$generalItemId]['active_attendees_count']);
        $this->assertSame(0, $items[$generalItemId]['cancelled_attendees_count']);
        $this->assertSame(4, $items[$generalItemId]['active_item_count']);
        $this->assertSame(4, $items[$generalItemId]['quantity']);
    }
}
