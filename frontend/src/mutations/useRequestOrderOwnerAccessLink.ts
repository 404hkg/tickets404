import {useMutation} from "@tanstack/react-query";
import {IdParam} from "../types.ts";
import {selfServiceClient} from "../api/self-service.client.ts";

export const useRequestOrderOwnerAccessLink = () => {
    return useMutation({
        mutationFn: ({eventId, orderShortId}: {
            eventId: IdParam;
            orderShortId: string;
        }) => selfServiceClient.requestOrderOwnerAccessLink(eventId, orderShortId)
    });
};
