import {strict as assert} from "node:assert";
import {test} from "node:test";
import {getOrderItemCount} from "../src/utilites/orderItemCount.ts";

test("uses active item counts, including zero, and supports older responses", () => {
    assert.equal(getOrderItemCount({quantity: 4, active_item_count: 2}), 2);
    assert.equal(getOrderItemCount({quantity: 4, active_item_count: 0}), 0);
    assert.equal(getOrderItemCount({quantity: 4}), 4);
});

test("sums distributed duplicate ticket rows alongside non-ticket quantities", () => {
    const items = [
        {quantity: 2, active_item_count: 1},
        {quantity: 2, active_item_count: 0},
        {quantity: 3, active_item_count: 3},
    ];
    assert.equal(items.reduce((sum, item) => sum + getOrderItemCount(item), 0), 4);
});
