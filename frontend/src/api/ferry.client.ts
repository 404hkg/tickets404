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
    arrival_label: string;
    boat_name: string | null;
    capacity: number;
    staff_hold: number;
    description: string | null;
    price?: number | null;
    is_hidden: boolean;
    sort_order: number;
    seats_available: number;
}

export type FerrySailingInput = Omit<FerrySailing, "id" | "seats_available" | "price"> & {price?: number};

const base = (eventId: IdParam) => `events/${eventId}/ferry`;

export const ferryClient = {
    piers: async (eventId: IdParam) =>
        (await api.get<GenericDataResponse<FerryPier[]>>(`${base(eventId)}/piers`)).data.data,
    sailings: async (eventId: IdParam) =>
        (await api.get<GenericDataResponse<FerrySailing[]>>(`${base(eventId)}/sailings`)).data.data,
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
};
