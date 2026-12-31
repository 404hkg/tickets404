import {useQuery} from "@tanstack/react-query";
import {orderClientPublic} from "../api/order.client.ts";
import {IdParam} from "../types.ts";

export const GET_INITIATE_STRIPE_SESSION_PUBLIC_QUERY_KEY = 'getStripSessionPublic';

export const useCreateStripePaymentIntent = (eventId: IdParam, orderShortId: IdParam, refundPolicyAcknowledged: boolean) => {
    return useQuery({
        queryKey: [GET_INITIATE_STRIPE_SESSION_PUBLIC_QUERY_KEY, eventId, orderShortId, refundPolicyAcknowledged],

        queryFn: async () => {
            const {client_secret, account_id, public_key, stripe_platform} = await orderClientPublic.createStripePaymentIntent(
                Number(eventId),
                String(orderShortId),
                refundPolicyAcknowledged,
            );
            return {client_secret, account_id, public_key, stripe_platform};
        },

        retry: false,
        staleTime: 0,
        gcTime: 0
    });
}
