import {api} from './client.ts';
import {GenericDataResponse, Order} from "../types.ts";
import {FerryDirection} from "./order.client.ts";

export interface FerryChangeSailing {
    id: number;
    direction: FerryDirection;
    departs_at: string;
    departure_pier: {name: string};
    remaining_seats: number;
    online_status: 'AVAILABLE' | 'FULL' | 'CLOSED';
}

export interface FerryChangeOptions {
    sailings: Record<FerryDirection, FerryChangeSailing[]>;
    whole_group_waitlist_attendee_ids: Record<FerryDirection, string[]>;
    attendees: Record<FerryDirection, {
        short_id: string;
        first_name: string;
        last_name: string;
        current_sailing: FerryChangeSailing;
        backup_sailing_id: number | null;
        provisional_sailing_id: number | null;
        missed_current_sailing: boolean;
        can_change: boolean;
        unavailable_reason: 'MANIFEST_LOCKED' | 'NO_AVAILABLE_SAILINGS' | null;
        eligible_sailing_ids: number[];
    }[]>;
}

export const ticketLookupClient = {
    sendTicketLookupEmail: async (email: string) => {
        const response = await api.post<GenericDataResponse<{ message: string }>>('public/ticket-lookup', { email });
        return response.data;
    },

    getOrdersByToken: async (token: string) => {
        const response = await api.get<GenericDataResponse<Order[]>>(`public/ticket-lookup/${token}`);
        return response.data;
    },

    ferryChanges: async (token: string, orderShortId: string) => {
        const response = await api.get<FerryChangeOptions>(
            `public/ticket-lookup/${token}/orders/${orderShortId}/ferry-changes`,
        );
        return response.data;
    },

    changeFerry: async (token: string, orderShortId: string, targetSailingId: number, attendeeShortIds: string[]) => {
        const response = await api.post<FerryChangeOptions>(`public/ticket-lookup/${token}/orders/${orderShortId}/ferry-changes`, {
            target_sailing_id: targetSailingId,
            attendee_short_ids: attendeeShortIds,
        });
        return response.data;
    },
}
