import {strict as assert} from "node:assert";
import {test} from "node:test";
import type {CheckoutRequirements, CheckoutSailing} from "../src/api/order.client.ts";
import {getFerrySailingCardPresentation} from "../src/components/routes/product-widget/CollectInformation/ferrySailingCardUtils.ts";
import {
    ferrySelectionsValid,
    getAssignedCount,
    getSailingIndices,
    setSailingCount,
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

const countRequirements = (): CheckoutRequirements => ({
    sailings: {
        OUTBOUND: [createSailing(), createSailing({id: 2, is_provisional: true, confirmation_status: "PROVISIONAL"})],
        RETURN: [],
    },
} as unknown as CheckoutRequirements);

test("split sailing counts are only valid once every ticket is assigned", () => {
    const requirements = countRequirements();
    const indices = [0, 1, 2, 3];
    const first = setSailingCount(requirements, indices, {}, {}, "OUTBOUND", 1, 2);

    assert.equal(getAssignedCount(requirements, indices, first.selections, "OUTBOUND"), 2);
    assert.equal(ferrySelectionsValid(requirements, indices, first.selections, first.backups), false);

    const second = setSailingCount(requirements, indices, first.selections, first.backups, "OUTBOUND", 2, 5);

    assert.equal(getAssignedCount(requirements, indices, second.selections, "OUTBOUND"), 4);
    assert.deepEqual(getSailingIndices(indices, second.selections, "OUTBOUND", 2), [2, 3]);
    assert.equal(ferrySelectionsValid(requirements, indices, second.selections, second.backups), false);
    assert.equal(ferrySelectionsValid(requirements, indices, second.selections, {
        2: {OUTBOUND: "REFUND"}, 3: {OUTBOUND: "REFUND"},
    }), true);
});

test("changing a sailing count keeps its shared backup choice in step", () => {
    const requirements = countRequirements();
    const indices = [0, 1, 2];
    const grown = setSailingCount(requirements, indices, {0: {OUTBOUND: 2}}, {0: {OUTBOUND: "REFUND"}}, "OUTBOUND", 2, 3);

    assert.deepEqual(grown.backups, {0: {OUTBOUND: "REFUND"}, 1: {OUTBOUND: "REFUND"}, 2: {OUTBOUND: "REFUND"}});

    const shrunk = setSailingCount(requirements, indices, grown.selections, grown.backups, "OUTBOUND", 2, 1);

    assert.deepEqual(shrunk.selections, {0: {OUTBOUND: 2}, 1: {}, 2: {}});
    assert.deepEqual(shrunk.backups, {0: {OUTBOUND: "REFUND"}, 1: {}, 2: {}});
});
