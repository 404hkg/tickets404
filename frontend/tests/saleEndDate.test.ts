import {strict as assert} from "node:assert";
import {test} from "node:test";
import type {Product, ProductPrice} from "../src/types.ts";
import {
    getSaleEndCountdownStartTime,
    getSaleEndCountdownParts,
    getSaleEndCountdownTimeoutDelay,
    getSaleEndExpiryTimeoutDelay,
    getActualSaleEndDeadline,
    getSaleEnd,
    isSaleEndCountdownUrgent,
    isBeforeSaleStart,
    shouldShowSaleEndCountdown,
} from "../src/components/routes/product-widget/SelectProducts/Prices/saleEndDate.ts";

const now = Date.parse("2026-01-01T00:00:00.000Z");
const product: Product = {
    title: "General admission",
    type: "TIERED" as Product["type"],
    product_type: "TICKET" as Product["product_type"],
    is_available: true,
};
const price: ProductPrice = {
    price: 10,
    is_available: true,
};

test("uses list and header date precedence instead of selecting the earliest date", () => {
    assert.deepEqual(
        getSaleEnd(
            {...product, sale_end_date: "2026-01-03T00:00:00.000Z"},
            {...price, sale_end_date: "2026-01-02T00:00:00.000Z"},
            "list",
            now,
        ),
        {date: "2026-01-02T00:00:00.000Z", source: "price", expired: false},
    );
    assert.deepEqual(
        getSaleEnd(
            {...product, sale_end_date: "2026-01-03T00:00:00.000Z"},
            {...price, sale_end_date: "2026-01-02T00:00:00.000Z"},
            "header",
            now,
        ),
        {date: "2026-01-03T00:00:00.000Z", source: "product", expired: false},
    );
    assert.deepEqual(
        getSaleEnd({...product, sale_end_date: "2026-01-03T00:00:00.000Z"}, price, "list", now),
        {date: "2026-01-03T00:00:00.000Z", source: "product", expired: false},
    );
    assert.deepEqual(
        getSaleEnd(product, {...price, sale_end_date: "2026-01-03T00:00:00.000Z"}, "header", now),
        {date: "2026-01-03T00:00:00.000Z", source: "price", expired: false},
    );
    assert.equal(getSaleEnd(product, price, "list", now), undefined);
});

test("validates only the selected date and does not fall back after it has expired", () => {
    assert.deepEqual(
        getSaleEnd(
            {...product, sale_end_date: "2026-01-03T00:00:00.000Z"},
            {...price, sale_end_date: "2025-12-31T23:59:59.000Z"},
            "list",
            now,
        ),
        {date: "2025-12-31T23:59:59.000Z", source: "price", expired: true},
    );
    assert.deepEqual(
        getSaleEnd(
            {...product, sale_end_date: "2025-12-31T23:59:59.000Z"},
            {...price, sale_end_date: "2026-01-03T00:00:00.000Z"},
            "header",
            now,
        ),
        {date: "2025-12-31T23:59:59.000Z", source: "product", expired: true},
    );
    assert.equal(getSaleEnd(product, {...price, sale_end_date: "not-a-date"}, "list", now), undefined);
    assert.equal(getSaleEnd({...product, is_after_sale_end_date: true}, price, "list", now), undefined);
    assert.equal(getSaleEnd(product, {...price, is_before_sale_start_date: true}, "list", now), undefined);
    assert.equal(getSaleEnd(product, {...price, is_available: false}, "list", now), undefined);
    assert.equal(getSaleEnd({...product, is_available: false}, price, "list", now), undefined);
    assert.equal(getSaleEnd({...product, is_sold_out: true}, price, "list", now), undefined);
    assert.equal(getSaleEnd(product, {...price, is_sold_out: true}, "list", now), undefined);
});

test("selection expires at either the product or price deadline", () => {
    assert.deepEqual(
        getActualSaleEndDeadline(
            {...product, sale_end_date: "2026-01-02T00:00:00.000Z"},
            {...price, sale_end_date: "2026-01-03T00:00:00.000Z"},
            now,
        ),
        {date: "2026-01-02T00:00:00.000Z", source: "product", expired: false},
    );
    assert.deepEqual(
        getActualSaleEndDeadline(
            {...product, sale_end_date: "2026-01-03T00:00:00.000Z"},
            {...price, sale_end_date: "2026-01-02T00:00:00.000Z"},
            now,
        ),
        {date: "2026-01-02T00:00:00.000Z", source: "price", expired: false},
    );
    assert.deepEqual(
        getActualSaleEndDeadline(
            {...product, sale_end_date: "2025-12-31T23:59:59.000Z"},
            {...price, sale_end_date: "2026-01-03T00:00:00.000Z"},
            now,
        ),
        {date: "2025-12-31T23:59:59.000Z", source: "product", expired: true},
    );
    assert.deepEqual(
        getActualSaleEndDeadline(
            {...product, sale_end_date: "2026-01-03T00:00:00.000Z"},
            {...price, sale_end_date: "2025-12-31T23:59:59.000Z"},
            now,
        ),
        {date: "2025-12-31T23:59:59.000Z", source: "price", expired: true},
    );
});

test("checks sale start timestamps even if availability flags are stale", () => {
    const futureStartProduct = {...product, sale_start_date: "2026-01-02T00:00:00.000Z"};
    const futureStartPrice = {...price, sale_start_date: "2026-01-02T00:00:00.000Z"};

    assert.equal(isBeforeSaleStart(futureStartProduct, price, now), true);
    assert.equal(isBeforeSaleStart(product, futureStartPrice, now), true);
    assert.equal(isBeforeSaleStart({...product, sale_start_date: "2025-12-31T23:59:59.000Z"}, price, now), false);
    assert.equal(getSaleEnd(product, futureStartPrice, "list", now), undefined);
});

test("shows the countdown only within seven days and initializes it without a placeholder", () => {
    const withinSevenDays = "2026-01-07T00:00:04.000Z";
    const exactlySevenDays = "2026-01-08T00:00:00.000Z";
    const beyondSevenDays = "2026-01-08T00:00:01.000Z";

    assert.equal(shouldShowSaleEndCountdown(withinSevenDays, now), true);
    assert.equal(shouldShowSaleEndCountdown(exactlySevenDays, now), false);
    assert.equal(shouldShowSaleEndCountdown(beyondSevenDays, now), false);
    assert.equal(shouldShowSaleEndCountdown("2025-12-31T23:59:59.000Z", now), false);
    assert.equal(isSaleEndCountdownUrgent("2026-01-01T00:04:59.000Z", now), true);
    assert.equal(isSaleEndCountdownUrgent("2026-01-01T00:05:00.000Z", now), false);
    assert.equal(getSaleEndCountdownStartTime(exactlySevenDays), now + 1);
    assert.equal(getSaleEndCountdownTimeoutDelay("2031-01-01T00:00:00.000Z", now), 2_147_000_000);
    assert.ok(getSaleEndCountdownTimeoutDelay("2031-01-01T00:00:00.000Z", now + 2_147_000_000) <= 2_147_000_000);
    assert.equal(getSaleEndExpiryTimeoutDelay("2031-01-01T00:00:00.000Z", now), 2_147_000_000);
    assert.deepEqual(getSaleEndCountdownParts(Date.parse(withinSevenDays) - now), {unit: "days", value: 6});
    assert.deepEqual(getSaleEndCountdownParts(86_400_000), {unit: "days", value: 1});
    assert.deepEqual(getSaleEndCountdownParts(Date.parse("2026-01-01T22:04:05.000Z") - now), {unit: "hours", value: 22});
    assert.deepEqual(getSaleEndCountdownParts(3_600_000), {unit: "hours", value: 1});
    assert.deepEqual(getSaleEndCountdownParts(Date.parse("2026-01-01T00:59:59.000Z") - now), {unit: "timer", minutes: "59", seconds: "59"});
});
