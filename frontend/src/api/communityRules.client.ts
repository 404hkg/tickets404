import {api} from "./client";
import {GenericDataResponse, IdParam} from "../types";

export type CommunityRulePhraseMode = "SINGLE" | "PER_RULE";

export interface CommunityRule {
    id: number;
    title: string;
    body: string;
    short_reminder: string;
    confirmation_phrase: string | null;
    quiz_question: string | null;
    quiz_options: string[] | null;
    quiz_correct_answer: number | null;
    is_group_only: boolean;
    is_active: boolean;
    sort_order: number;
    version: number;
}

export interface CommunityRuleSettings {
    is_enabled: boolean;
    confirmation_phrase: string;
    phrase_mode: CommunityRulePhraseMode;
    rules_version: number;
}

export type CommunityRuleInput = Pick<CommunityRule, "title" | "body" | "short_reminder" | "confirmation_phrase" | "is_group_only" | "is_active"> &
    Partial<Pick<CommunityRule, "quiz_question" | "quiz_options" | "quiz_correct_answer">>;
export type CommunityRuleSettingsInput = Pick<CommunityRuleSettings, "is_enabled" | "confirmation_phrase" | "phrase_mode">;

const base = (eventId: IdParam) => `events/${eventId}/community-rules`;

export const communityRulesClient = {
    get: async (eventId: IdParam) =>
        (await api.get<GenericDataResponse<{settings: CommunityRuleSettings; rules: CommunityRule[]}>>(base(eventId))).data.data,
    saveSettings: async (eventId: IdParam, settings: CommunityRuleSettingsInput) =>
        api.put(`${base(eventId)}/settings`, settings),
    saveRule: async (eventId: IdParam, rule: CommunityRuleInput, id?: number) =>
        id ? api.put(`${base(eventId)}/${id}`, rule) : api.post(base(eventId), rule),
    deleteRule: async (eventId: IdParam, id: number) => api.delete(`${base(eventId)}/${id}`),
    reorder: async (eventId: IdParam, ruleIds: number[]) =>
        api.put(`${base(eventId)}/reorder`, {rule_ids: ruleIds}),
    copy: async (eventId: IdParam, sourceEventId: number) =>
        api.post(`${base(eventId)}/copy`, {source_event_id: sourceEventId}),
};
