import {publicApi} from "./public-client.ts";
import {IdParam} from "../types.ts";

export interface SelfServiceUpdateResult {
    success: boolean;
    short_id_changed: boolean;
    new_short_id?: string;
    message: string;
    warning?: string;
    email_sent?: boolean;
}

export interface EditAttendeeData {
    first_name?: string;
    last_name?: string;
    email?: string;
}

export interface EditOrderData {
    first_name?: string;
    last_name?: string;
    email?: string;
}

export interface FerryAssignmentDirection {
    direction: "OUTBOUND" | "RETURN";
    attendees: {short_id: string; first_name: string; last_name: string; sailing_id: number}[];
    sailings: {
        id: number;
        departs_at: string;
        departure_pier: {name: string};
        remaining_seats: number;
        online_status: "AVAILABLE" | "FULL" | "CLOSED";
        held_seats: number;
        is_offered: boolean;
    }[];
}

export interface FerryAssignments {
    directions: FerryAssignmentDirection[];
}

export interface FerryAssignment {
    attendee_short_id: string;
    sailing_id: number;
}

export const selfServiceClient = {
    requestOrderOwnerAccessLink: async (eventId: IdParam, orderShortId: string): Promise<{message: string}> => {
        const response = await publicApi.post(
            `/events/${eventId}/order/${orderShortId}/request-access-link`
        );
        return response.data;
    },

    ferryAssignments: async (eventId: IdParam, orderShortId: string): Promise<FerryAssignments> => {
        const response = await publicApi.get(`/events/${eventId}/order/${orderShortId}/ferry-assignments`);
        return response.data;
    },

    updateFerryAssignments: async (
        eventId: IdParam,
        orderShortId: string,
        assignments: FerryAssignment[]
    ): Promise<FerryAssignments> => {
        const response = await publicApi.put(
            `/events/${eventId}/order/${orderShortId}/ferry-assignments`,
            {assignments}
        );
        return response.data;
    },

    editAttendee: async (
        eventId: IdParam,
        orderShortId: string,
        attendeeShortId: string,
        data: EditAttendeeData
    ): Promise<SelfServiceUpdateResult> => {
        const response = await publicApi.patch(
            `/events/${eventId}/order/${orderShortId}/attendees/${attendeeShortId}`,
            data
        );
        return response.data;
    },

    editOrder: async (
        eventId: IdParam,
        orderShortId: string,
        data: EditOrderData
    ): Promise<SelfServiceUpdateResult> => {
        const response = await publicApi.patch(
            `/events/${eventId}/order/${orderShortId}`,
            data
        );
        return response.data;
    },

    resendAttendeeTicket: async (
        eventId: IdParam,
        orderShortId: string,
        attendeeShortId: string
    ): Promise<{ success: boolean; message: string }> => {
        const response = await publicApi.post(
            `/events/${eventId}/order/${orderShortId}/attendees/${attendeeShortId}/resend-ticket`
        );
        return response.data;
    },

    resendOrderConfirmation: async (
        eventId: IdParam,
        orderShortId: string
    ): Promise<{ success: boolean; message: string }> => {
        const response = await publicApi.post(
            `/events/${eventId}/order/${orderShortId}/resend-confirmation`
        );
        return response.data;
    },
};
