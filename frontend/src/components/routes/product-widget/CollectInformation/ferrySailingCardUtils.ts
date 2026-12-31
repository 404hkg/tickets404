import type {CheckoutSailing} from "../../../../api/order.client.ts";

export type FerryPendingPassengerStatus = "below-minimum" | "minimum-reached" | null;

export const getFerrySailingCardPresentation = (
    sailing: CheckoutSailing,
    directionSailings: CheckoutSailing[],
    selected: boolean,
) => ({
    expanded: selected,
    showPrice: directionSailings.some(item => item.price > 0),
    pendingPassengerStatus: !sailing.is_provisional || sailing.min_passengers == null
        ? null
        : sailing.paid_opt_in_count >= sailing.min_passengers
            ? "minimum-reached" as const
            : "below-minimum" as const,
});
