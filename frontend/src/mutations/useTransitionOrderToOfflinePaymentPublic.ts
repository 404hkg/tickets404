import {orderClientPublic} from "../api/order.client.ts";
import {IdParam} from "../types.ts";
import {useMutation} from "@tanstack/react-query";

export const useTransitionOrderToOfflinePaymentPublic = () => {
    return useMutation({
        mutationFn: ({eventId, orderShortId, refundPolicyAcknowledged}: {
            eventId: IdParam,
            orderShortId: IdParam,
            refundPolicyAcknowledged: boolean,
        }) => {
            return orderClientPublic.transitionToOfflinePayment(eventId, orderShortId, refundPolicyAcknowledged);
        }
    });
}
