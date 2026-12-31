import {strict as assert} from "node:assert";
import {test} from "node:test";
import type {CheckoutRequirements, CheckoutSailing} from "../src/api/order.client.ts";
import {getFerrySailingCardPresentation} from "../src/components/routes/product-widget/CollectInformation/ferrySailingCardUtils.ts";
import {
    ferrySelectionsValid,
} from "../src/components/routes/product-widget/CollectInformation/ferrySailingSelections.ts";
import type {FerryBackupSelections, FerrySelections} from "../src/components/routes/product-widget/CollectInformation/ferrySailingSelections.ts";

const createSailing = (overrides: Partial<CheckoutSailing> = {}): CheckoutSailing => ({
    id: 1,
    direction: "OUTBOUND",
    departs_at: "2027-02-27T20:45:00Z",
    arrives_at: "2027-02-27T22:45:00Z",
    arrival_label: null,
    boat_name: null,
    capacity: 60,
    staff_hold: 0,
    remaining_seats: 60,
    price: 0,
    description: null,
    confirmation_status: "CONFIRMED",
    min_passengers: null,
    paid_opt_in_count: 0,
    confirmation_deadline_at: null,
    is_provisional: false,
    departure_pier: {
        name: "Central Pier",
        colour: null,
        symbol: "circle",
        is_tbc: false,
        short_description: null,
    },
    ...overrides,
});

test("ferry card presentation expands only the selected sailing and hides prices when all sailings are free", () => {
    const freeSailing = createSailing();
    const unselected = getFerrySailingCardPresentation(freeSailing, [freeSailing], false);
    const selected = getFerrySailingCardPresentation(freeSailing, [freeSailing], true);

    assert.equal(unselected.expanded, false);
    assert.equal(unselected.showPrice, false);
    assert.equal(selected.expanded, true);
});

test("ferry card presentation shows included prices when any sailing has a surcharge", () => {
    const freeSailing = createSailing();
    const paidSailing = createSailing({id: 2, price: 25});

    assert.equal(getFerrySailingCardPresentation(freeSailing, [freeSailing, paidSailing], false).showPrice, true);
});

test("ferry card presentation distinguishes pending passenger counts", () => {
    const pendingSailing = createSailing({is_provisional: true, min_passengers: 6, paid_opt_in_count: 0});
    const minimumReached = createSailing({is_provisional: true, min_passengers: 6, paid_opt_in_count: 6});
    const confirmedSailing = createSailing({min_passengers: 6, paid_opt_in_count: 6});

    assert.equal(getFerrySailingCardPresentation(pendingSailing, [pendingSailing], false).pendingPassengerStatus, "below-minimum");
    assert.equal(getFerrySailingCardPresentation(minimumReached, [minimumReached], false).pendingPassengerStatus, "minimum-reached");
    assert.equal(getFerrySailingCardPresentation(confirmedSailing, [confirmedSailing], false).pendingPassengerStatus, null);
});

test("a refund selection satisfies a pending sailing without requiring a confirmed backup", () => {
    const pendingSailing = createSailing({is_provisional: true, min_passengers: 6, remaining_seats: 1});
    const requirements = {
        sailings: {OUTBOUND: [pendingSailing], RETURN: []},
    } as CheckoutRequirements;
    const selections: FerrySelections = {0: {OUTBOUND: pendingSailing.id}};
    const noBackup: FerryBackupSelections = {};
    const refundBackup: FerryBackupSelections = {0: {OUTBOUND: "REFUND"}};

    assert.equal(ferrySelectionsValid(requirements, [0], selections, noBackup), false);
    assert.equal(ferrySelectionsValid(requirements, [0], selections, refundBackup), true);
});
