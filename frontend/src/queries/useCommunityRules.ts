import {useMutation, useQuery, useQueryClient} from "@tanstack/react-query";
import {communityRulesClient, CommunityRuleInput, CommunityRuleSettingsInput} from "../api/communityRules.client";
import {IdParam} from "../types";

export const useCommunityRules = (eventId: IdParam) => {
    const queryClient = useQueryClient();
    const queryKey = ["community-rules", eventId];
    const invalidate = () => queryClient.invalidateQueries({queryKey});
    const rules = useQuery({
        queryKey,
        queryFn: () => communityRulesClient.get(eventId),
        enabled: !!eventId,
    });
    const saveSettings = useMutation({
        mutationFn: (settings: CommunityRuleSettingsInput) => communityRulesClient.saveSettings(eventId, settings),
        onSuccess: invalidate,
    });
    const saveRule = useMutation({
        mutationFn: ({rule, id}: {rule: CommunityRuleInput; id?: number}) => communityRulesClient.saveRule(eventId, rule, id),
        onSuccess: invalidate,
    });
    const deleteRule = useMutation({
        mutationFn: (id: number) => communityRulesClient.deleteRule(eventId, id),
        onSuccess: invalidate,
    });
    const reorder = useMutation({
        mutationFn: (ids: number[]) => communityRulesClient.reorder(eventId, ids),
        onSuccess: invalidate,
    });
    const copy = useMutation({
        mutationFn: (sourceEventId: number) => communityRulesClient.copy(eventId, sourceEventId),
        onSuccess: invalidate,
    });
    return {rules, saveSettings, saveRule, deleteRule, reorder, copy};
};
