import {useMutation, useQuery, useQueryClient} from "@tanstack/react-query";
import {ferryClient, FerryPierInput, FerrySailingInput} from "../api/ferry.client";
import {IdParam} from "../types";

export const useFerry = (eventId: IdParam) => {
    const queryClient = useQueryClient();
    const queryKey = ["ferry", eventId];
    const invalidate = () => queryClient.invalidateQueries({queryKey});
    const piers = useQuery({
        queryKey: [...queryKey, "piers"],
        queryFn: () => ferryClient.piers(eventId),
        enabled: !!eventId,
    });
    const sailings = useQuery({
        queryKey: [...queryKey, "sailings"],
        queryFn: () => ferryClient.sailings(eventId),
        enabled: !!eventId,
    });
    const refundWindow = useQuery({
        queryKey: [...queryKey, "refund-window"],
        queryFn: () => ferryClient.refundWindow(eventId),
        enabled: !!eventId,
    });
    const savePier = useMutation({
        mutationFn: ({pier, id}: {pier: FerryPierInput; id?: number}) => ferryClient.savePier(eventId, pier, id),
        onSuccess: invalidate,
    });
    const deletePier = useMutation({
        mutationFn: (id: number) => ferryClient.deletePier(eventId, id),
        onSuccess: invalidate,
    });
    const reorderPiers = useMutation({
        mutationFn: (ids: number[]) => ferryClient.reorderPiers(eventId, ids),
        onSuccess: invalidate,
    });
    const saveSailing = useMutation({
        mutationFn: ({sailing, id}: {sailing: FerrySailingInput; id?: number}) =>
            ferryClient.saveSailing(eventId, sailing, id),
        onSuccess: invalidate,
    });
    const deleteSailing = useMutation({
        mutationFn: (id: number) => ferryClient.deleteSailing(eventId, id),
        onSuccess: invalidate,
    });
    const copy = useMutation({
        mutationFn: ({sourceEventId, daysShift}: {sourceEventId: number; daysShift: number}) =>
            ferryClient.copy(eventId, sourceEventId, daysShift),
        onSuccess: invalidate,
    });
    const saveRefundWindow = useMutation({
        mutationFn: (hours: number) => ferryClient.saveRefundWindow(eventId, hours),
        onSuccess: invalidate,
    });
    const saveChangeCutoff = useMutation({
        mutationFn: (hours: number) => ferryClient.saveChangeCutoff(eventId, hours),
        onSuccess: invalidate,
    });
    const confirmSailing = useMutation({
        mutationFn: (id: number) => ferryClient.confirmSailing(eventId, id),
        onSuccess: invalidate,
    });
    const cancelSailing = useMutation({
        mutationFn: (id: number) => ferryClient.cancelSailing(eventId, id),
        onSuccess: invalidate,
    });

    return {piers, sailings, refundWindow, saveRefundWindow, saveChangeCutoff, confirmSailing, cancelSailing, savePier, deletePier, reorderPiers, saveSailing, deleteSailing, copy};
};

export const useFerryBookings = (eventId: IdParam, sailingId: number) => useQuery({
    queryKey: ["ferry", eventId, "bookings", sailingId],
    queryFn: () => ferryClient.bookings(eventId, sailingId),
    enabled: !!eventId && !!sailingId,
});

export const useFerryWaitlist = (eventId: IdParam, sailingId: number) => useQuery({
    queryKey: ["ferry", eventId, "waitlist", sailingId],
    queryFn: () => ferryClient.waitlist(eventId, sailingId),
    enabled: !!eventId && !!sailingId,
});

export const useUpdateFerryWaitlistEntry = (eventId: IdParam, sailingId: number) => {
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: ({entryId, status}: {entryId: number; status: "LEFT" | "WAITING"}) =>
            ferryClient.updateWaitlist(eventId, entryId, status),
        onSuccess: () => {
            queryClient.invalidateQueries({queryKey: ["ferry", eventId, "waitlist", sailingId]});
            queryClient.invalidateQueries({queryKey: ["ferry", eventId, "sailings"]});
        },
    });
};

export const useMoveFerryBooking = (eventId: IdParam) => {
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: ({bookingId, targetSailingId, allowOverbook, notifyGuest}: {bookingId: number; targetSailingId: number; allowOverbook: boolean; notifyGuest: boolean}) =>
            ferryClient.moveBooking(eventId, bookingId, targetSailingId, allowOverbook, notifyGuest),
        onSuccess: () => queryClient.invalidateQueries({queryKey: ["ferry", eventId]}),
        onError: () => queryClient.invalidateQueries({queryKey: ["ferry", eventId]}),
    });
};

export const useUpdateFerryBackupChoice = (eventId: IdParam) => {
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: ({bookingId, backupSailingId}: {bookingId: number; backupSailingId: number | null}) =>
            ferryClient.updateBackupChoice(eventId, bookingId, backupSailingId),
        onSuccess: () => queryClient.invalidateQueries({queryKey: ["ferry", eventId]}),
        onError: () => queryClient.invalidateQueries({queryKey: ["ferry", eventId]}),
    });
};
