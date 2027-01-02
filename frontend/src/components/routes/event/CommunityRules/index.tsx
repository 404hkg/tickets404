import {t} from "@lingui/macro";
import {ActionIcon, Alert, Button, Checkbox, Group, Radio, Select, Stack, Switch, Table, Text, Textarea, TextInput, Title} from "@mantine/core";
import {useForm} from "@mantine/form";
import {IconArrowDown, IconArrowUp, IconPencil, IconTrash} from "@tabler/icons-react";
import {useState} from "react";
import {useParams} from "react-router";
import {CommunityRule, CommunityRuleInput, CommunityRuleSettings} from "../../../../api/communityRules.client";
import {useFormErrorResponseHandler} from "../../../../hooks/useFormErrorResponseHandler";
import {useCommunityRules} from "../../../../queries/useCommunityRules";
import {useGetEvents} from "../../../../queries/useGetEvents";
import {confirmationDialog} from "../../../../utilites/confirmationDialog";
import {showError, showSuccess} from "../../../../utilites/notifications";
import {CreateButton} from "../../../common/CreateButton";
import {Modal, ModalFooter} from "../../../common/Modal";
import {PageBody} from "../../../common/PageBody";
import {PageTitle} from "../../../common/PageTitle";
import {RequirePermission, WriteAccess} from "../../../common/WriteAccess";
import classes from "./CommunityRules.module.scss";

type Actions = ReturnType<typeof useCommunityRules>;

function SettingsForm({settings, actions}: {settings: CommunityRuleSettings; actions: Actions}) {
    const handleError = useFormErrorResponseHandler();
    const rulesVersion = settings.rules_version;
    const form = useForm({
        initialValues: {is_enabled: settings.is_enabled, confirmation_phrase: settings.confirmation_phrase ?? "", phrase_mode: settings.phrase_mode ?? "SINGLE"},
        validate: {confirmation_phrase: (value, values) => values.phrase_mode !== "SINGLE" || value.trim() ? null : t`Required`},
    });

    return <form onSubmit={form.onSubmit(async values => {
        try {
            await actions.saveSettings.mutateAsync({...values, confirmation_phrase: values.confirmation_phrase.trim()});
            showSuccess(t`Changes saved`);
        } catch (error) {
            handleError(form, error);
        }
    })}>
        <Stack>
            <Switch label={t`Enable community rules`} {...form.getInputProps("is_enabled", {type: "checkbox"})}/>
            <Select label={t`Confirmation phrase mode`} data={[
                {value: "SINGLE", label: t`One phrase for all rules`},
                {value: "PER_RULE", label: t`Different phrase per rule`},
            ]} allowDeselect={false} {...form.getInputProps("phrase_mode")}/>
            {form.values.phrase_mode === "SINGLE" && <TextInput label={t`Confirmation phrase`} required maxLength={120} {...form.getInputProps("confirmation_phrase")}/>}
            {form.values.phrase_mode === "PER_RULE" && form.errors.confirmation_phrase && <Alert color="red">{form.errors.confirmation_phrase}</Alert>}
            <Text size="sm">{t`Rules version: ${rulesVersion}`}</Text>
            <Group><Button type="submit" loading={actions.saveSettings.isPending}>{t`Save settings`}</Button></Group>
        </Stack>
    </form>;
}

function RuleModal({rule, settings, actions, onClose}: {rule: CommunityRule | null; settings: CommunityRuleSettings; actions: Actions; onClose: () => void}) {
    const handleError = useFormErrorResponseHandler();
    const form = useForm({
        initialValues: {
            title: rule?.title ?? "",
            body: rule?.body ?? "",
            short_reminder: rule?.short_reminder ?? "",
            confirmation_phrase: rule?.confirmation_phrase ?? "",
            is_group_only: rule?.is_group_only ?? false,
            is_active: rule?.is_active ?? true,
            has_quiz: !!rule?.quiz_question,
            quiz_question: rule?.quiz_question ?? "",
            quiz_options: rule?.quiz_options ?? ["", ""],
            quiz_correct_answer: rule?.quiz_correct_answer ?? null as number | null,
        },
        validate: {
            title: value => value.trim() ? null : t`Required`,
            body: value => value.trim() ? null : t`Required`,
            short_reminder: value => value.trim() ? null : t`Required`,
            confirmation_phrase: (value, values) => !values.is_active || values.is_group_only || values.has_quiz || settings.phrase_mode !== "PER_RULE" || value.trim() ? null : t`Required`,
            quiz_question: (value, values) => !values.has_quiz || value.trim() ? null : t`Required`,
            quiz_options: (value, values) => {
                if (!values.has_quiz) return null;
                if (value.length < 2 || value.length > 4 || value.some(option => !option.trim())) return t`Enter 2 to 4 choices.`;
                return new Set(value.map(option => option.trim().toLowerCase())).size === value.length ? null : t`Choices must be different.`;
            },
            quiz_correct_answer: (value, values) => !values.has_quiz || (value !== null && value >= 0 && value < values.quiz_options.length) ? null : t`Select the correct answer.`,
        },
    });

    return <Modal opened onClose={onClose} heading={rule ? t`Edit rule` : t`Add rule`} size="md">
        <form onSubmit={form.onSubmit(async values => {
            try {
                const {has_quiz, quiz_question, quiz_options, quiz_correct_answer, ...ruleValues} = values;
                await actions.saveRule.mutateAsync({
                    id: rule?.id,
                    rule: {...ruleValues, title: values.title.trim(), body: values.body.trim(), short_reminder: values.short_reminder.trim(),
                        confirmation_phrase: values.is_group_only ? null : values.confirmation_phrase.trim() || null,
                        quiz_question: has_quiz ? quiz_question.trim() : null,
                        quiz_options: has_quiz ? quiz_options.map(option => option.trim()) : null,
                        quiz_correct_answer: has_quiz ? quiz_correct_answer : null},
                });
                showSuccess(t`Rules saved`);
                onClose();
            } catch (error) {
                handleError(form, error);
            }
        })}>
            <TextInput label={t`Title`} required maxLength={120} {...form.getInputProps("title")}/>
            <Textarea label={t`Body`} required {...form.getInputProps("body")}/>
            <TextInput label={t`Short reminder`} required maxLength={160} {...form.getInputProps("short_reminder")}/>
            <Checkbox label={t`Group only`} {...form.getInputProps("is_group_only", {type: "checkbox"})}/>
            {form.values.is_group_only && !form.values.has_quiz
                ? <Text size="sm">{t`Group rules only require clicking I agree.`}</Text>
                : !form.values.is_group_only && <TextInput label={t`Confirmation phrase`} required={form.values.is_active && !form.values.has_quiz && settings.phrase_mode === "PER_RULE"} maxLength={120} {...form.getInputProps("confirmation_phrase")}/>}
            <Checkbox label={t`Active`} {...form.getInputProps("is_active", {type: "checkbox"})}/>
            <Switch label={t`Add a multiple-choice question`} {...form.getInputProps("has_quiz", {type: "checkbox"})}/>
            {form.values.has_quiz && <Stack gap="sm">
                <TextInput label={t`Question`} required maxLength={500} {...form.getInputProps("quiz_question")}/>
                <Radio.Group label={t`Correct answer`} required
                    value={form.values.quiz_correct_answer === null ? "" : String(form.values.quiz_correct_answer)}
                    onChange={value => form.setFieldValue("quiz_correct_answer", Number(value))}
                    error={form.errors.quiz_correct_answer}>
                    <Stack gap="xs">
                        {form.values.quiz_options.map((_, index) => <Group key={index} align="center" wrap="nowrap" className={classes.choiceRow}>
                            <Radio value={String(index)} aria-label={t`Mark choice ${index + 1} as correct`}/>
                            <TextInput label={t`Choice ${index + 1}`} required maxLength={120} style={{flex: 1}}
                                {...form.getInputProps(`quiz_options.${index}`)}/>
                            {form.values.quiz_options.length > 2 && <ActionIcon type="button" variant="subtle" color="red"
                                aria-label={t`Remove choice ${index + 1}`} onClick={() => {
                                    form.removeListItem("quiz_options", index);
                                    const correct = form.values.quiz_correct_answer;
                                    if (correct !== null && correct >= index) {
                                        form.setFieldValue("quiz_correct_answer", correct === index ? null : correct - 1);
                                    }
                                }}><IconTrash size={18}/></ActionIcon>}
                        </Group>)}
                    </Stack>
                </Radio.Group>
                {form.errors.quiz_options && <Text c="red" size="sm">{form.errors.quiz_options}</Text>}
                {form.values.quiz_options.length < 4 && <Group><Button type="button" variant="default"
                    onClick={() => form.insertListItem("quiz_options", "")}>{t`Add choice`}</Button></Group>}
            </Stack>}
            <ModalFooter>
                <Button variant="default" onClick={onClose}>{t`Cancel`}</Button>
                <Button type="submit" loading={actions.saveRule.isPending}>{t`Save`}</Button>
            </ModalFooter>
        </form>
    </Modal>;
}

function CopyModal({eventId, actions, onClose}: {eventId: string | undefined; actions: Actions; onClose: () => void}) {
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState("");
    const [sourceId, setSourceId] = useState<string | null>(null);
    const {data, isLoading, isError} = useGetEvents({pageNumber: page, perPage: 50, query: search});
    const options = (data?.data ?? []).filter(event => event.id != null && String(event.id) !== eventId)
        .map(event => ({value: String(event.id), label: event.title}));

    return <Modal opened onClose={onClose} heading={t`Copy from event`} size="md">
        <form onSubmit={async event => {
            event.preventDefault();
            if (!sourceId) return;
            try {
                await actions.copy.mutateAsync(Number(sourceId));
                showSuccess(t`Changes saved`);
                onClose();
            } catch {
                showError(t`Something went wrong. Please try again.`);
            }
        }}>
            <Alert color="orange">{t`Copying replaces all community rules and settings in this event.`}</Alert>
            {isError && <Alert color="red">{t`Could not load events. Please try again.`}</Alert>}
            <TextInput label={t`Search events`} value={search} onChange={event => {
                setSearch(event.currentTarget.value); setPage(1); setSourceId(null);
            }}/>
            <Select label={t`Source event`} placeholder={isLoading ? t`Loading...` : t`Select an event`}
                data={options} value={sourceId} onChange={setSourceId} searchable required disabled={isLoading || isError}/>
            <Group>
                <Button type="button" variant="subtle" disabled={page <= 1} onClick={() => {setPage(page - 1); setSourceId(null);}}>{t`Previous`}</Button>
                <Button type="button" variant="subtle" disabled={!data?.meta?.last_page || page >= Number(data.meta.last_page)} onClick={() => {setPage(page + 1); setSourceId(null);}}>{t`Next`}</Button>
            </Group>
            <ModalFooter>
                <Button variant="default" onClick={onClose}>{t`Cancel`}</Button>
                <Button type="submit" disabled={!sourceId} loading={actions.copy.isPending}>{t`Copy`}</Button>
            </ModalFooter>
        </form>
    </Modal>;
}

function CommunityRulesContent() {
    const {eventId} = useParams();
    const actions = useCommunityRules(eventId);
    const [ruleModal, setRuleModal] = useState<CommunityRule | "new" | null>(null);
    const [copyOpen, setCopyOpen] = useState(false);
    const rules = [...(actions.rules.data?.rules ?? [])].sort((a, b) => a.sort_order - b.sort_order);
    const settings = actions.rules.data?.settings;
    const busy = actions.saveRule.isPending || actions.reorder.isPending || actions.deleteRule.isPending || actions.copy.isPending || actions.rules.isFetching;

    const moveRule = async (index: number, step: number) => {
        const ids = rules.map(rule => rule.id);
        const target = index + step;
        if (target < 0 || target >= ids.length) return;
        [ids[index], ids[target]] = [ids[target], ids[index]];
        try {
            await actions.reorder.mutateAsync(ids);
        } catch {
            showError(t`Something went wrong. Please try again.`);
        }
    };

    const toggleRule = async (rule: CommunityRule, field: "is_active" | "is_group_only", checked: boolean) => {
        const input: CommunityRuleInput = {
            title: rule.title, body: rule.body, short_reminder: rule.short_reminder,
            confirmation_phrase: field === "is_group_only" && checked ? null : rule.confirmation_phrase ?? null,
            is_active: rule.is_active, is_group_only: rule.is_group_only, [field]: checked,
            quiz_question: rule.quiz_question, quiz_options: rule.quiz_options, quiz_correct_answer: rule.quiz_correct_answer,
        };
        try {
            await actions.saveRule.mutateAsync({id: rule.id, rule: input});
        } catch {
            showError(t`Something went wrong. Please try again.`);
        }
    };

    return <PageBody>
        <PageTitle>{t`Community Rules`}</PageTitle>
        {actions.rules.isError && <Alert color="red">{t`Could not load community rules. Please try again.`}</Alert>}
        {actions.rules.isLoading && <Text>{t`Loading...`}</Text>}
        {settings && <Stack gap="xl">
            <WriteAccess><SettingsForm key={`${settings.is_enabled}:${settings.confirmation_phrase}:${settings.phrase_mode}`} settings={settings} actions={actions}/></WriteAccess>
            <Group justify="space-between">
                <Title order={2}>{t`Community Rules`}</Title>
                <Group>
                    <WriteAccess><Button variant="default" disabled={busy} onClick={() => setCopyOpen(true)}>{t`Copy from event`}</Button></WriteAccess>
                    <CreateButton disabled={busy} onClick={() => setRuleModal("new")}>{t`Add rule`}</CreateButton>
                </Group>
            </Group>
            {rules.length === 0 ? <Text>{t`No rules yet.`}</Text> : <Table><Table.Tbody>{rules.map((rule, index) =>
                <Table.Tr key={rule.id}>
                    <Table.Td><Text fw={600}>{rule.title}</Text><Text size="sm">{rule.body}</Text><Text size="sm">{rule.short_reminder}</Text>
                        {rule.quiz_question ? <Text size="sm">{rule.quiz_question}</Text>
                            : rule.is_group_only ? <Text size="sm">{t`Group rules only require clicking I agree.`}</Text>
                            : rule.confirmation_phrase && <Text size="sm">{t`Confirmation phrase`}: {rule.confirmation_phrase}</Text>}</Table.Td>
                    <Table.Td><WriteAccess><Switch label={t`Active`} checked={rule.is_active} disabled={busy} onChange={event => toggleRule(rule, "is_active", event.currentTarget.checked)}/></WriteAccess></Table.Td>
                    <Table.Td><WriteAccess><Switch label={t`Group only`} checked={rule.is_group_only} disabled={busy} onChange={event => toggleRule(rule, "is_group_only", event.currentTarget.checked)}/></WriteAccess></Table.Td>
                    <Table.Td><WriteAccess><Group justify="flex-end" gap="xs">
                        <ActionIcon variant="subtle" aria-label={t`Move up`} disabled={busy || index === 0} onClick={() => moveRule(index, -1)}><IconArrowUp size={18}/></ActionIcon>
                        <ActionIcon variant="subtle" aria-label={t`Move down`} disabled={busy || index === rules.length - 1} onClick={() => moveRule(index, 1)}><IconArrowDown size={18}/></ActionIcon>
                        <ActionIcon variant="subtle" aria-label={t`Edit rule`} disabled={busy} onClick={() => setRuleModal(rule)}><IconPencil size={18}/></ActionIcon>
                        <ActionIcon variant="subtle" color="red" aria-label={t`Delete rule`} disabled={busy} onClick={() => confirmationDialog(t`Delete this rule?`, () => {
                            actions.deleteRule.mutate(rule.id, {onError: () => showError(t`Something went wrong. Please try again.`)});
                        }, {destructive: true})}><IconTrash size={18}/></ActionIcon>
                    </Group></WriteAccess></Table.Td>
                </Table.Tr>
            )}</Table.Tbody></Table>}
        </Stack>}
        {ruleModal && settings && <RuleModal rule={ruleModal === "new" ? null : ruleModal} settings={settings} actions={actions} onClose={() => setRuleModal(null)}/>}
        {copyOpen && <CopyModal eventId={eventId} actions={actions} onClose={() => setCopyOpen(false)}/>}
    </PageBody>;
}

export default function CommunityRules() {
    return <RequirePermission permission="EDIT"><CommunityRulesContent/></RequirePermission>;
}
