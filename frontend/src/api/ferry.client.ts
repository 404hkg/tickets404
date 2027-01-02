import {api} from "./client";
import {GenericDataResponse, IdParam} from "../types";

export type FerrySymbol = "circle" | "triangle" | "square" | "diamond" | "star";
export type FerryDirection = "OUTBOUND" | "RETURN";

export interface FerryPier {
    id: number;
    name: string;
    short_description: string | null;
    colour: string;
    symbol: FerrySymbol;
    sort_order: number;
    is_tbc: boolean;
}

export type FerryPierInput = Omit<FerryPier, "id" | "sort_order">;

export interface FerrySailing {
    id: number;
    direction: FerryDirection;
    departs_at: string;
    arrives_at: string | null;
    departure_pier_id: number;
    arrival_label: string | null;
    boat_name: string | null;
    capacity: number;
    staff_hold: number;
    description: string | null;
    price?: number | null;
    is_hidden: boolean;
    sort_order: number;
    seats_available: number;
    booked_count: number;
    bookable_capacity: number;
    remaining_seats: number;
    waitlist_hold: number;
    waitlist_count: number;
    min_passengers: number | null;
    paid_opt_in_count: number;
    confirmation_deadline_at: string | null;
    confirmation_status: "CONFIRMED" | "PROVISIONAL" | "CANCELLED_NOT_MET";
    include_processing_fee_on_refund: boolean;
    refund_window_hours: number | null;
    change_cutoff_hours: number | null;
    manifest_locked: boolean;
}

export type FerrySailingInput = Omit<FerrySailing, "id" | "seats_available" | "price" | "booked_count" | "bookable_capacity" | "remaining_seats" | "waitlist_hold" | "waitlist_count" | "paid_opt_in_count" | "confirmation_status"> & {price?: number; notify_guests?: boolean};

export interface FerryBooking {
    id: number;
    attendee_id: number;
    ferry_sailing_id: number;
    direction: FerryDirection;
    created_at: string;
    attendee_name: string;
    email: string | null;
    order_short_id: string | null;
    order_status: string | null;
    booking_status: string;
    refund_if_not_running: boolean;
    ticket_name: string | null;
    provisional_status: "OPTED_IN" | "PENDING_CONFIRMATION" | "CANCELLED_NOT_MET" | null;
    backup_sailing_id: number | null;
    pending_sailing: {id: number; pier_name: string; departs_at: string} | null;
    can_edit_backup_choice: boolean;
}

export interface FerryWaitlistEntry {
    id: number;
    position: number;
    attendees: {id: number; name: string}[];
    order_short_id?: string;
    preference: "ANY_SINGLE_SEAT" | "WHOLE_GROUP";
    missed_offers_count: number;
    status: string;
    offer_expires_at: string | null;
}

const base = (eventId: IdParam) => `events/${eventId}/ferry`;

export const ferryClient = {
    piers: async (eventId: IdParam) =>
        (await api.get<GenericDataResponse<FerryPier[]>>(`${base(eventId)}/piers`)).data.data,
    sailings: async (eventId: IdParam) =>
        (await api.get<GenericDataResponse<FerrySailing[]>>(`${base(eventId)}/sailings`)).data.data,
    bookings: async (eventId: IdParam, sailingId: number) =>
        (await api.get<GenericDataResponse<FerryBooking[]>>(`${base(eventId)}/sailings/${sailingId}/bookings`)).data.data,
    waitlist: async (eventId: IdParam, sailingId: number) =>
        (await api.get<GenericDataResponse<FerryWaitlistEntry[]>>(`${base(eventId)}/sailings/${sailingId}/waitlist`)).data.data,
    exportBookings: async (eventId: IdParam, sailingId: number) =>
        api.get<Blob>(`${base(eventId)}/sailings/${sailingId}/bookings/export`, {responseType: "blob"}),
    moveBooking: async (eventId: IdParam, bookingId: number, targetSailingId: number, allowOverbook: boolean, notifyGuest: boolean) =>
        api.put(`${base(eventId)}/bookings/${bookingId}/move`, {target_sailing_id: targetSailingId, allow_overbook: allowOverbook, notify_guest: notifyGuest}),
    updateBackupChoice: async (eventId: IdParam, bookingId: number, backupSailingId: number | null) =>
        api.put(`${base(eventId)}/bookings/${bookingId}/backup-choice`, {backup_sailing_id: backupSailingId}),
    updateWaitlist: async (eventId: IdParam, entryId: number, status: "LEFT" | "WAITING") =>
        api.put(`${base(eventId)}/waitlist/${entryId}`, {status}),
    savePier: async (eventId: IdParam, pier: FerryPierInput, id?: number) =>
        id ? api.put(`${base(eventId)}/piers/${id}`, pier) : api.post(`${base(eventId)}/piers`, pier),
    deletePier: async (eventId: IdParam, id: number) =>
        api.delete(`${base(eventId)}/piers/${id}`),
    reorderPiers: async (eventId: IdParam, pierIds: number[]) =>
        api.put(`${base(eventId)}/piers/reorder`, {pier_ids: pierIds}),
    saveSailing: async (eventId: IdParam, sailing: FerrySailingInput, id?: number) =>
        id ? api.put(`${base(eventId)}/sailings/${id}`, sailing) : api.post(`${base(eventId)}/sailings`, sailing),
    deleteSailing: async (eventId: IdParam, id: number) =>
        api.delete(`${base(eventId)}/sailings/${id}`),
    copy: async (eventId: IdParam, sourceEventId: number, daysShift: number) =>
        api.post(`${base(eventId)}/copy`, {source_event_id: sourceEventId, days_shift: daysShift}),
    refundWindow: async (eventId: IdParam) =>
        (await api.get<{refund_window_hours: number; ferry_change_cutoff_hours: number}>(`${base(eventId)}/refund-window`)).data,
    saveRefundWindow: async (eventId: IdParam, refundWindowHours: number) =>
        api.put(`${base(eventId)}/refund-window`, {refund_window_hours: refundWindowHours}),
    saveChangeCutoff: async (eventId: IdParam, hours: number) =>
        api.put(`${base(eventId)}/refund-window`, {ferry_change_cutoff_hours: hours}),
    confirmSailing: async (eventId: IdParam, sailingId: number) =>
        api.post(`${base(eventId)}/sailings/${sailingId}/confirm`),
    cancelSailing: async (eventId: IdParam, sailingId: number) =>
        api.post(`${base(eventId)}/sailings/${sailingId}/cancel`),
};
