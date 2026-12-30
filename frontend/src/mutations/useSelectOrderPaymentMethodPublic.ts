import {useMutation} from "@tanstack/react-query";
import {orderClientPublic} from "../api/order.client.ts";
import {IdParam} from "../types.ts";

export const useSelectOrderPaymentMethodPublic = () => {
    return useMutation({
        mutationFn: ({eventId, orderShortId, paymentProvider}: {
            eventId: IdParam,
            orderShortId: IdParam,
            paymentProvider: 'STRIPE' | 'OFFLINE',
        }) => orderClientPublic.selectPaymentMethod(eventId, orderShortId, paymentProvider),
    });
}
