import {publicApi} from "./public-client.ts";
import {
    GenericDataResponse,
    GenericPaginatedResponse,
    IdParam,
    Order,
    QueryFilters,
    StripePaymentIntent
} from "../types.ts";
import {api} from "./client.ts";
import {queryParamsHelper} from "../utilites/queryParamsHelper.ts";
import {CommunityRulePhraseMode} from "./communityRules.client.ts";

export interface OrderDetails {
    first_name: string,
    last_name: string,
    email: string,
}

export interface AttendeeDetails extends OrderDetails {
    product_id: number,
}

export interface FinaliseOrderPayload {
    order: OrderDetails,
    refund_policy_acknowledged?: boolean,
    individual_attendee_details?: boolean,
    products: (AttendeeDetails & {
        product_price_id: number | string,
        ferry_sailings?: Partial<Record<FerryDirection, number | null>>,
        ferry_backup_sailings?: Partial<Record<FerryDirection, number | null>>,
        ferry_refund_if_not_running?: Partial<Record<FerryDirection, boolean>>,
        ferry_waitlist?: Partial<Record<FerryDirection, {
            sailing_id: number;
            preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP';
        }>>,
    })[],
    community_rules?: {
        agreed_rule_ids: number[],
        confirmation_phrase: string,
        rule_confirmation_phrases?: Record<number, string>,
        quiz_answers?: Record<number, number>,
    },
}

export type FerryDirection = 'OUTBOUND' | 'RETURN';

export interface CheckoutSailing {
    id: number;
    direction: FerryDirection;
    departs_at: string;
    arrives_at: string | null;
    arrival_label: string | null;
    boat_name: string | null;
    capacity: number;
    staff_hold: number;
    remaining_seats: number;
    price: number;
    description: string | null;
    confirmation_status: "CONFIRMED" | "PROVISIONAL";
    min_passengers: number | null;
    paid_opt_in_count: number;
    confirmation_deadline_at: string | null;
    is_provisional: boolean;
    refund_window_hours?: number | null;
    departure_pier: {
        name: string;
        colour: string | null;
        symbol: string | null;
        is_tbc: boolean;
        short_description: string | null;
    };
}

export interface CheckoutRequirements {
    sailings: Record<FerryDirection, CheckoutSailing[]>;
    community_rules: {
        settings: {is_enabled: boolean; confirmation_phrase: string; phrase_mode?: CommunityRulePhraseMode; rules_version: number};
        rules: {id: number; title: string; body: string; short_reminder: string | null; confirmation_phrase?: string | null; is_group_only: boolean; sort_order: number;
            quiz_question?: string | null; quiz_options?: string[] | null; quiz_correct_answer?: number | null}[];
    };
}

export interface PublicFerryWaitlistJoinResponse {
    id: number;
    position: number;
    leave_url: string;
}

export interface EditOrderPayload {
    first_name: string,
    last_name: string,
    email: string | null,
    notes: string,
}

export interface ProductPriceQuantityFormValue {
    price?: number,
    quantity: number,
    price_id: number,
    seat_uids?: string[],
}

export interface ProductFormValue {
    product_id: number,
    quantities: ProductPriceQuantityFormValue[],
    event_occurrence_id?: number,
}

export interface ProductFormPayload {
    products?: ProductFormValue[],
    promo_code: string | null,
    affiliate_code?: string | null,
    widget_id?: string | null,
    session_identifier?: string,
}

export interface RefundOrderPayload {
    amount?: number;
    notify_buyer: boolean;
    cancel_order: boolean;
    refund_type?: 'FULL' | 'PARTIAL';
    ticket_action?: 'KEEP_VALID' | 'VOID_SELECTED' | 'VOID_ALL';
    attendee_ids?: number[];
    request_id?: string;
    include_processing_fee?: boolean;
}

export const orderClient = {
    all: async (eventId: IdParam, pagination: QueryFilters) => {
        const response = await api.get<GenericPaginatedResponse<Order>>(
            `events/${eventId}/orders` + queryParamsHelper.buildQueryString(pagination),
        );
        return response.data;
    },

    findByID: async (eventId: IdParam, orderId: IdParam) => {
        const response = await api.get<GenericDataResponse<Order>>(`events/${eventId}/orders/${orderId}`);
        return response.data;
    },

    refund: async (eventId: IdParam, orderId: IdParam, refundPayload: RefundOrderPayload) => {
        const response = await api.post<GenericDataResponse<Order>>('events/' + eventId + '/orders/' + orderId + '/refund', refundPayload);
        return response.data;
    },

    markAsRefunded: async (eventId: IdParam, orderId: IdParam, note: string | null) => {
        const response = await api.post<GenericDataResponse<Order>>(
            `events/${eventId}/orders/${orderId}/mark-refunded`,
            {note},
        );
        return response.data;
    },

    resendConfirmation: async (eventId: IdParam, orderId: IdParam) => {
        const response = await api.post<GenericDataResponse<Order>>('events/' + eventId + '/orders/' + orderId + '/resend_confirmation');
        return response.data;
    },

    cancel: async (eventId: IdParam, orderId: IdParam, refund?: boolean, notifyBuyer?: boolean) => {
        const response = await api.post<GenericDataResponse<Order>>('events/' + eventId + '/orders/' + orderId + '/cancel', {
            refund: refund ?? false,
            ...(notifyBuyer !== undefined ? {notify_buyer: notifyBuyer} : {}),
        });
        return response.data;
    },

    exportOrders: async (eventId: IdParam, eventOccurrenceId?: number | null, productIds: IdParam[] = []): Promise<Blob> => {
        const body = {
            ...(eventOccurrenceId ? {event_occurrence_id: eventOccurrenceId} : {}),
            ...(productIds.length > 0 ? {product_ids: productIds} : {}),
        };
        const response = await api.post(`events/${eventId}/orders/export`, body, {
            responseType: 'blob',
        });

        return new Blob([response.data]);
    },

    markAsPaid: async (eventId: IdParam, orderId: IdParam) => {
        const response = await api.post<GenericDataResponse<Order>>('events/' + eventId + '/orders/' + orderId + '/mark-as-paid');
        return response.data;
    },

    rejectPaymentProof: async (eventId: IdParam, orderId: IdParam, reason: string | null) => {
        const response = await api.post<GenericDataResponse<Order>>(
            `events/${eventId}/orders/${orderId}/reject-payment-proof`,
            {reason},
        );
        return response.data;
    },

    downloadPaymentProof: async (eventId: IdParam, orderId: IdParam): Promise<Blob> => {
        const response = await api.get(`events/${eventId}/orders/${orderId}/payment-proof`, {
            responseType: 'blob',
        });
        return new Blob([response.data]);
    },

    downloadInvoice: async (eventId: IdParam, orderId: IdParam): Promise<Blob> => {
        const response = await api.get(`events/${eventId}/orders/${orderId}/invoice`, {
            responseType: 'blob',
        });

        return new Blob([response.data]);
    },

    editOrder: async (eventId: IdParam, orderId: IdParam, payload: EditOrderPayload) => {
        const response = await api.put<GenericDataResponse<Order>>(`events/${eventId}/orders/${orderId}`, payload);
        return response.data;
    }
}

export const orderClientPublic = {
    ferryWaitlistSailings: async (eventId: number) => {
        const response = await publicApi.get<GenericDataResponse<Record<FerryDirection, CheckoutSailing[]>>>(
            `events/${eventId}/ferry/waitlist-sailings`
        );
        return response.data.data;
    },

    joinFerryWaitlist: async (
        eventId: number,
        sailingId: number,
        attendeeShortIds: string[],
        preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP',
    ) => {
        const response = await publicApi.post<GenericDataResponse<PublicFerryWaitlistJoinResponse>>(
            `events/${eventId}/ferry/sailings/${sailingId}/waitlist`,
            {attendee_short_ids: attendeeShortIds, preference}
        );
        return response.data.data;
    },

    checkoutRequirements: async (eventId: number, orderShortId: string) => {
        const response = await publicApi.get<GenericDataResponse<CheckoutRequirements>>(
            `events/${eventId}/order/${orderShortId}/checkout-requirements`
        );
        return response.data;
    },

    create: async (eventId: number, createOrderPayload: ProductFormPayload) => {
        const response = await publicApi.post<GenericDataResponse<Order>>('events/' + eventId + '/order', createOrderPayload);
        return response.data;
    },

    findByShortId: async (
        eventId: number,
        orderShortId: string,
        includes: string[] = []
    ) => {
        const query = new URLSearchParams();
        if (includes.length > 0) {
            query.append("include", includes.join(","));
        }

        const response = await publicApi.get<GenericDataResponse<Order>>(
            `events/${eventId}/order/${orderShortId}?${query.toString()}`
        );

        return response.data;
    },

    findOrderStripePaymentIntent: async (eventId: number, orderShortId: string) => {
        return await publicApi.get<StripePaymentIntent>(`events/${eventId}/order/${orderShortId}/stripe/payment_intent`);
    },

    createStripePaymentIntent: async (eventId: number, orderShortId: string, refundPolicyAcknowledged: boolean) => {
        const response = await publicApi.post<{
            client_secret: string,
            account_id?: string,
            public_key: string,
            stripe_platform?: string,
        }>(`events/${eventId}/order/${orderShortId}/stripe/payment_intent`, {
            refund_policy_acknowledged: refundPolicyAcknowledged,
        });
        return response.data;
    },

    finaliseOrder: async (
        eventId: number,
        orderShortId: string,
        payload: FinaliseOrderPayload
    ) => {
        const response = await publicApi.put<GenericDataResponse<Order>>(`events/${eventId}/order/${orderShortId}`, payload);
        return response.data;
    },

    transitionToOfflinePayment: async (eventId: IdParam, orderShortId: IdParam, refundPolicyAcknowledged: boolean) => {
        const response = await publicApi.post<GenericDataResponse<Order>>(`events/${eventId}/order/${orderShortId}/await-offline-payment`, {
            refund_policy_acknowledged: refundPolicyAcknowledged,
        });
        return response.data;
    },

    selectPaymentMethod: async (eventId: IdParam, orderShortId: IdParam, paymentProvider: 'STRIPE' | 'OFFLINE') => {
        const response = await publicApi.post<GenericDataResponse<Order>>(
            `events/${eventId}/order/${orderShortId}/payment-method`,
            {payment_provider: paymentProvider},
        );
        return response.data;
    },

    createPaymentLink: async (eventId: IdParam, orderShortId: IdParam) => {
        const response = await publicApi.post<GenericDataResponse<Order>>(`events/${eventId}/order/${orderShortId}/payment-link`);
        return response.data;
    },

    submitPaymentProof: async (eventId: IdParam, orderShortId: IdParam, proofToken: string, payload: FormData) => {
        payload.append('proof_token', proofToken);
        const response = await publicApi.post<GenericDataResponse<Order>>(
            `events/${eventId}/order/${orderShortId}/payment-proof`,
            payload,
        );
        return response.data;
    },

    downloadInvoice: async (eventId: IdParam, orderShortId: IdParam): Promise<Blob> => {
        const response = await publicApi.get(`events/${eventId}/order/${orderShortId}/invoice`, {
            responseType: 'blob',
        });

        return new Blob([response.data]);
    },

    abandonOrder: async (eventId: IdParam, orderShortId: IdParam) => {
        const response = await publicApi.post<GenericDataResponse<Order>>(`events/${eventId}/order/${orderShortId}/abandon`);
        return response.data;
    },
}
