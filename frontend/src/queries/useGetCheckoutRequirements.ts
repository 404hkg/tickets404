import {useQuery} from "@tanstack/react-query";
import {orderClientPublic} from "../api/order.client.ts";
import {IdParam} from "../types.ts";
import {getCheckoutSessionIdentifier} from "../utilites/checkoutSession.ts";

export const useGetCheckoutRequirements = (eventId: IdParam, orderShortId: IdParam, enabled: boolean) => useQuery({
    queryKey: ['checkoutRequirements', eventId, orderShortId, getCheckoutSessionIdentifier(String(orderShortId))],
    queryFn: async () => (await orderClientPublic.checkoutRequirements(Number(eventId), String(orderShortId))).data,
    enabled,
    refetchOnWindowFocus: false,
    retry: false,
});
