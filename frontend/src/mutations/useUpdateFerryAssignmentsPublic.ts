import {useMutation, useQueryClient} from "@tanstack/react-query";
import {FerryAssignment, selfServiceClient} from "../api/self-service.client.ts";
import {IdParam} from "../types.ts";
import {GET_FERRY_ASSIGNMENTS_PUBLIC_QUERY_KEY} from "../queries/useGetFerryAssignmentsPublic.ts";
import {GET_ORDER_PUBLIC_QUERY_KEY} from "../queries/useGetOrderPublic.ts";

export const useUpdateFerryAssignmentsPublic = () => {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({eventId, orderShortId, assignments}: {
            eventId: IdParam;
            orderShortId: string;
            assignments: FerryAssignment[];
        }) => selfServiceClient.updateFerryAssignments(eventId, orderShortId, assignments),
        onSettled: () => Promise.all([
            queryClient.invalidateQueries({queryKey: [GET_FERRY_ASSIGNMENTS_PUBLIC_QUERY_KEY]}),
            queryClient.invalidateQueries({queryKey: [GET_ORDER_PUBLIC_QUERY_KEY]}),
        ]),
    });
};
