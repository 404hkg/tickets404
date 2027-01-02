import {useQuery} from "@tanstack/react-query";
import {selfServiceClient} from "../api/self-service.client.ts";
import {IdParam} from "../types.ts";

export const GET_FERRY_ASSIGNMENTS_PUBLIC_QUERY_KEY = "getFerryAssignmentsPublic";

export const useGetFerryAssignmentsPublic = (eventId: IdParam, orderShortId: string) => useQuery({
    queryKey: [GET_FERRY_ASSIGNMENTS_PUBLIC_QUERY_KEY, eventId, orderShortId],
    queryFn: () => selfServiceClient.ferryAssignments(eventId, orderShortId),
    retry: false,
});
