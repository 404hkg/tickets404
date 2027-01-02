import {t} from "@lingui/macro";
import {Alert, Button, FileInput, Paper, Select, Stack, Text, TextInput, Textarea} from "@mantine/core";
import {useForm} from "@mantine/form";
import {useMutation, useQueryClient} from "@tanstack/react-query";
import {IconCheck} from "@tabler/icons-react";
import {useLocation, useParams} from "react-router";
import {orderClientPublic} from "../../../../../api/order.client.ts";
import {Order} from "../../../../../types.ts";
import {showError, showSuccess} from "../../../../../utilites/notifications.tsx";
import {GET_ORDER_PUBLIC_QUERY_KEY} from "../../../../../queries/useGetOrderPublic.ts";

type Props = {order: Order; helpNote?: string | null};

export const SubmitPaymentProof = ({order, helpNote}: Props) => {
    const {eventId, orderShortId} = useParams();
    const location = useLocation();
    const queryClient = useQueryClient();
    const proofToken = new URLSearchParams(location.search).get("proof_token") ?? order.payment_proof_token;
    const form = useForm({
        initialValues: {
            method: "FPS" as "FPS" | "PayMe" | "Other",
            file: null as File | null,
            reference: "",
            note: "",
        },
        validate: {
            file: (file) => !file ? t`Choose a screenshot or PDF to upload` : null,
        },
    });
    const mutation = useMutation({
        mutationFn: () => {
            const body = new FormData();
            body.append("method", form.values.method);
            body.append("file", form.values.file!);
            if (form.values.reference) body.append("reference", form.values.reference);
            if (form.values.note) body.append("note", form.values.note);
            return orderClientPublic.submitPaymentProof(eventId!, orderShortId!, proofToken!, body);
        },
        onSuccess: () => {
            showSuccess(t`Payment proof submitted for organizer review`);
            form.reset();
            queryClient.invalidateQueries({queryKey: [GET_ORDER_PUBLIC_QUERY_KEY]});
        },
        onError: () => showError(t`Could not submit payment proof. Please try again.`),
    });

    return (
        <Paper withBorder p="md" radius="md" mt="md">
            <Stack>
                <Text fw={600}>{t`Submit proof of payment`}</Text>
                {helpNote && <Text size="sm">{helpNote}</Text>}
                {order.payment_proof_submitted_at && (
                    <Alert icon={<IconCheck size={16}/>} color="blue">
                        {t`Payment proof submitted — pending organizer review. You can upload a replacement while your order is awaiting payment.`}
                    </Alert>
                )}
                {!proofToken ? (
                    <Text size="sm" c="dimmed">
                        {t`Use the secure link in your order email to upload payment proof.`}
                    </Text>
                ) : (
                    <form onSubmit={form.onSubmit(() => mutation.mutate())}>
                        <Stack>
                            <Select
                                label={t`Payment method`}
                                data={[
                                    {value: "FPS", label: t`FPS`},
                                    {value: "PayMe", label: t`PayMe`},
                                    {value: "Other", label: t`Other`},
                                ]}
                                {...form.getInputProps("method")}
                            />
                            <FileInput
                                label={t`Screenshot or PDF`}
                                description={t`JPG, PNG, WebP, HEIC or PDF, up to 10 MB`}
                                accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif,application/pdf"
                                {...form.getInputProps("file")}
                            />
                            <TextInput label={t`Transfer reference (optional)`} {...form.getInputProps("reference")}/>
                            <Textarea label={t`Note (optional)`} maxLength={1000} {...form.getInputProps("note")}/>
                            <Button type="submit" loading={mutation.isPending}>{t`Submit payment proof`}</Button>
                        </Stack>
                    </form>
                )}
            </Stack>
        </Paper>
    );
};
