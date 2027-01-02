import {strict as assert} from "node:assert";
import {test} from "node:test";
import {getOrderItemCount} from "../src/utilites/orderItemCount.ts";

test("uses active item counts, including zero, and supports older responses", () => {
    assert.equal(getOrderItemCount({quantity: 4, product_type: 'TICKET', active_item_count: 2}), 2);
    assert.equal(getOrderItemCount({quantity: 4, product_type: 'TICKET', active_item_count: 0}), 0);
    assert.equal(getOrderItemCount({quantity: 4}), 4);
});

test("sums distributed duplicate ticket rows alongside non-ticket quantities", () => {
    const items = [
        {quantity: 2, product_type: 'TICKET', active_item_count: 1},
        {quantity: 2, product_type: 'TICKET', active_item_count: 0},
        {quantity: 3, product_type: 'GENERAL', active_item_count: 0},
    ];
    assert.equal(items.reduce((sum, item) => sum + getOrderItemCount(item), 0), 4);
});

test("counts one ticket and one add-on in the order drawer", () => {
    const items = [
        {quantity: 1, product_type: 'TICKET', active_item_count: 1},
        {quantity: 1, product_type: 'GENERAL', active_item_count: 0},
    ];
    assert.equal(items.reduce((sum, item) => sum + getOrderItemCount(item), 0), 2);
});
