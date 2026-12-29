import {Button, Checkbox, Group, LoadingOverlay, NumberInput, Paper, Radio, Stack, Text, Title} from "@mantine/core";
import {GenericModalProps, IdParam} from "../../../types.ts";
import {useForm} from "@mantine/form";
import {useParams} from "react-router";
import {useGetOrder} from "../../../queries/useGetOrder.ts";
import {useEffect, useRef} from "react";
import {Currency} from "../../common/Currency";
import {useRefundOrder} from "../../../mutations/useRefundOrder.ts";
import {RefundOrderPayload} from "../../../api/order.client.ts";
import {useFormErrorResponseHandler} from "../../../hooks/useFormErrorResponseHandler.tsx";
import {IconCash, IconCreditCard} from "@tabler/icons-react";
import {Callout} from "../../common/Callout";
import {showError, showSuccess} from "../../../utilites/notifications.tsx";
import {Modal, ModalFooter} from "../../common/Modal";
import classes from './RefundOrderModal.module.scss';
import {t} from "@lingui/macro";
import {isOfflineOrder} from "../../../utilites/orderHelper.ts";
import {isTerminalRefundFailure} from "../../../utilites/refundRequest.ts";
import {currencyDecimalScale, minorUnitFactor} from "../../../utilites/currency.ts";

interface RefundOrderModalProps extends GenericModalProps {
    orderId: IdParam;
}

interface RefundFormValues {
    amount: number | string;
    refund_type: 'FULL' | 'PARTIAL';
    ticket_action: 'KEEP_VALID' | 'VOID_SELECTED' | 'VOID_ALL';
    attendee_ids: number[];
    notify_buyer: boolean;
    include_processing_fee: boolean;
}

const refundAmounts = (order: {
    currency: string;
    total_gross: number;
    total_refunded: number;
    total_fee: number;
    refund_processing_fee?: number | null;
}) => {
    const factor = minorUnitFactor(order.currency);
    const remaining = Math.max(0, Math.round(order.total_gross * factor) - Math.round(order.total_refunded * factor));
    const fee = Math.min(remaining, Math.max(0, Math.round((order.refund_processing_fee ?? order.total_fee ?? 0) * factor)));
    return {remaining: remaining / factor, fee: fee / factor, subtotal: (remaining - fee) / factor};
};

export const RefundOrderModal = ({onClose, orderId}: RefundOrderModalProps) => {
    const {eventId} = useParams();
    const {data: order, isFetching} = useGetOrder(eventId, orderId);
    const mutation = useRefundOrder();
    const formErrorResponseHandler = useFormErrorResponseHandler();
    const requestIds = useRef<Record<string, string>>({});
    const ticketActionChanged = useRef(false);
    const initializedOrderId = useRef<IdParam | undefined>(undefined);
    const pendingKey = `refund-pending:${eventId}:${orderId}`;
    const decimalScale = order ? currencyDecimalScale(order.currency) : 2;
    const multiplier = 10 ** decimalScale;
    const {remaining: remainingAmount, fee: processingFee, subtotal: netRemainingAmount} = order
        ? refundAmounts(order)
        : {remaining: 0, fee: 0, subtotal: 0};
    const form = useForm<RefundFormValues>({
        initialValues: {
            amount: '',
            refund_type: 'FULL',
            ticket_action: 'VOID_ALL',
            attendee_ids: [],
            notify_buyer: true,
            include_processing_fee: false,
        },
        validate: {
            amount: (value, values) => {
                const maximum = values.include_processing_fee ? remainingAmount : netRemainingAmount;
                const amount = Number(value);
                return !Number.isFinite(amount) || amount <= 0 || amount > maximum
                    || Math.abs(amount * multiplier - Math.round(amount * multiplier)) > 1e-8
                    ? t`Enter a valid refund amount` : null;
            },
            attendee_ids: (value, values) => values.ticket_action === 'VOID_SELECTED' && !value.length
                ? t`No tickets selected` : null,
        },
    });

    useEffect(() => {
        if (order && initializedOrderId.current !== order.id) {
            initializedOrderId.current = order.id;
            form.setFieldValue('amount', refundAmounts(order).subtotal);
        }
        if (!order || isFetching || order.refund_status === 'REFUND_PENDING') {
            return;
        }
        try {
            const key = sessionStorage.getItem(pendingKey);
            if (key) {
                sessionStorage.removeItem(key);
                sessionStorage.removeItem(pendingKey);
                delete requestIds.current[key];
            }
        } catch {
            return;
        }
    }, [order, isFetching, pendingKey, form]);

    if (!order) {
        return <LoadingOverlay visible/>;
    }

    const isOffline = isOfflineOrder(order);
    const activeAttendees = (order.attendees ?? []).filter(attendee => attendee.status === 'ACTIVE' && attendee.id != null);

    const handleSubmit = (values: RefundFormValues) => {
        const payload: RefundOrderPayload = {
            amount: Number(values.amount),
            notify_buyer: values.notify_buyer,
            cancel_order: false,
            refund_type: values.refund_type,
            ticket_action: values.ticket_action,
            include_processing_fee: values.include_processing_fee,
            ...(values.ticket_action === 'VOID_SELECTED'
                ? {attendee_ids: [...values.attendee_ids].sort((a, b) => a - b)} : {}),
        };
        const key = `refund-request:${eventId}:${orderId}:${JSON.stringify(payload)}`;
        let requestId = requestIds.current[key];
        try {
            requestId ||= sessionStorage.getItem(key) ?? '';
            if (!requestId) {
                requestId = crypto.randomUUID();
                sessionStorage.setItem(key, requestId);
            }
        } catch {
            if (!requestId) {
                showError(t`Something went wrong`);
                return;
            }
        }
        if (!requestId) {
            showError(t`Something went wrong`);
            return;
        }
        requestIds.current[key] = requestId;

        const clearRequestId = () => {
            try {
                sessionStorage.removeItem(key);
            } catch {
                delete requestIds.current[key];
            }
            delete requestIds.current[key];
        };

        mutation.mutate({eventId, orderId, refundData: {...payload, request_id: requestId}}, {
            onSuccess: response => {
                if (response.data.refund_status === 'REFUND_PENDING') {
                    try {
                        sessionStorage.setItem(pendingKey, key);
                    } catch {
                        requestIds.current[key] = requestId;
                    }
                } else {
                    clearRequestId();
                }
                showSuccess(isOffline ? t`Refund recorded successfully.` : t`Your refund is processing.`);
                onClose();
            },
            onError: error => {
                if (isTerminalRefundFailure(error)) {
                    clearRequestId();
                }
                formErrorResponseHandler(form, error);
            },
        });
    };

    const maximumRefundAmount = form.values.include_processing_fee ? remainingAmount : netRemainingAmount;
    const currentRefundAmount = Math.max(0, Number(form.values.amount) || 0);
    const includedProcessingFee = form.values.include_processing_fee
        ? Math.min(processingFee, Math.max(0, currentRefundAmount - netRemainingAmount))
        : 0;
    return (
        <Modal opened onClose={onClose} heading={
            <Group gap="xs">
                <IconCreditCard size={24}/>
                <Title order={4}>{t`Refund Order ${order.public_id || ''}`}</Title>
            </Group>
        } size="md" padding="lg">
            {order.refund_status === 'REFUND_PENDING' || order.refund_status === 'REFUNDED' ? (
                <Stack gap="md">
                    <Callout variant="info">
                        {order.refund_status === 'REFUND_PENDING'
                            ? t`There is a refund pending. Please wait for it to complete before requesting another refund.`
                            : t`This order has already been refunded.`}
                    </Callout>
                    <Button onClick={onClose} variant="light">{t`Close`}</Button>
                </Stack>
            ) : (
                <form onSubmit={form.onSubmit(handleSubmit)}>
                    <Stack gap="md">
                        {isOffline && <Callout variant="warning">
                            {t`This order was paid offline. Refunding it will only update your reporting — you will need to return the payment to the customer yourself.`}
                        </Callout>}
                        <Paper radius="md" p="md" withBorder>
                            <Stack gap="sm">
                                <Group justify="space-between">
                                    <Text size="sm" c="dimmed">{t`Subtotal`}</Text>
                                    <Currency currency={order.currency} price={order.total_before_additions}/>
                                </Group>
                                <Group justify="space-between">
                                    <Text size="sm" c="dimmed">{t`Order Total`}</Text>
                                    <Currency currency={order.currency} price={order.total_gross}/>
                                </Group>
                                {order.total_refunded > 0 && <Group justify="space-between">
                                    <Text size="sm" c="dimmed">{t`Already Refunded`}</Text>
                                    <Text c="red">-<Currency currency={order.currency} price={order.total_refunded}/></Text>
                                </Group>}
                                <Group justify="space-between" className={classes.remainingRow}>
                                    <Text size="sm" fw={500}>{t`Available to Refund`}</Text>
                                    <Text fw={700}><Currency currency={order.currency} price={remainingAmount}/></Text>
                                </Group>
                                <Group justify="space-between">
                                    <Text size="sm" c="dimmed">{t`Remaining amount excluding processing fee`}</Text>
                                    <Text size="sm"><Currency currency={order.currency} price={netRemainingAmount}/></Text>
                                </Group>
                                <Group justify="space-between">
                                    <Text size="sm" c="dimmed">{t`Refund excluding processing fee`}</Text>
                                    <Text size="sm"><Currency currency={order.currency}
                                        price={currentRefundAmount - includedProcessingFee}/></Text>
                                </Group>
                                <Group justify="space-between">
                                    <Text size="sm" c="dimmed">
                                        {form.values.include_processing_fee
                                            ? t`Processing fee (included)`
                                            : t`Processing fee (retained)`}
                                    </Text>
                                    <Text size="sm"><Currency currency={order.currency}
                                        price={form.values.include_processing_fee ? includedProcessingFee : processingFee}/></Text>
                                </Group>
                                <Group justify="space-between">
                                    <Text size="sm" fw={500}>{t`Total refund`}</Text>
                                    <Text size="sm" fw={600}><Currency currency={order.currency}
                                        price={currentRefundAmount}/></Text>
                                </Group>
                            </Stack>
                        </Paper>
                        <Radio.Group label={t`Refund order`} value={form.values.refund_type}
                            onChange={value => {
                                const refundType = value as RefundFormValues['refund_type'];
                                form.setFieldValue('refund_type', refundType);
                                form.setFieldValue('amount', maximumRefundAmount);
                                if (!ticketActionChanged.current) {
                                    form.setFieldValue('ticket_action', refundType === 'FULL' ? 'VOID_ALL' : 'KEEP_VALID');
                                }
                            }}>
                            <Stack gap="xs" mt="xs">
                                <Radio value="FULL" label={t`Full refund`}/>
                                <Radio value="PARTIAL" label={t`Partial refund`}/>
                            </Stack>
                        </Radio.Group>
                        <NumberInput
                            {...form.getInputProps('amount')}
                            onChange={value => {
                                const amount = Number(value);
                                form.setFieldValue('amount', value);
                                form.setFieldValue('refund_type', amount === maximumRefundAmount ? 'FULL' : 'PARTIAL');
                                if (!ticketActionChanged.current) {
                                    form.setFieldValue('ticket_action', amount === maximumRefundAmount ? 'VOID_ALL' : 'KEEP_VALID');
                                }
                            }}
                            label={t`Refund amount`}
                            max={maximumRefundAmount} min={10 ** -decimalScale} decimalScale={decimalScale} fixedDecimalScale
                            leftSection={<IconCash size={20}/>}
                            rightSection={<Text size="sm" c="dimmed">{order.currency}</Text>}
                            required
                        />
                        <Checkbox
                            checked={form.values.include_processing_fee}
                            onChange={event => {
                                const checked = event.currentTarget.checked;
                                const amount = checked ? remainingAmount : netRemainingAmount;
                                form.setFieldValue('include_processing_fee', checked);
                                form.setFieldValue('amount', amount);
                                form.setFieldValue('refund_type', 'FULL');
                                if (!ticketActionChanged.current) {
                                    form.setFieldValue('ticket_action', 'VOID_ALL');
                                }
                                form.clearFieldError('amount');
                            }}
                            label={t`Include processing fee in refund`}
                        />
                        <Radio.Group label={t`Tickets`} value={form.values.ticket_action}
                            onChange={value => {
                                ticketActionChanged.current = true;
                                form.setFieldValue('ticket_action', value as RefundFormValues['ticket_action']);
                            }}>
                            <Stack gap="xs" mt="xs">
                                <Radio value="KEEP_VALID" label={t`Keep all tickets valid`}/>
                                {activeAttendees.length >= 2 && <Radio value="VOID_SELECTED" label={t`Cancel selected tickets`}/>}
                                <Radio value="VOID_ALL" label={t`Cancel all tickets`}/>
                            </Stack>
                        </Radio.Group>
                        {form.values.ticket_action === 'VOID_SELECTED' && <Checkbox.Group
                            label={t`Select tickets`}
                            error={form.errors.attendee_ids}
                            value={form.values.attendee_ids.map(String)}
                            onChange={values => form.setFieldValue('attendee_ids', values.map(Number))}
                        >
                            <Stack gap="xs" mt="xs">
                                {activeAttendees.map(attendee => <Checkbox key={attendee.id} value={String(attendee.id)}
                                    label={`${attendee.first_name} ${attendee.last_name}${attendee.seat_label ? ` · ${attendee.seat_label}` : ''}`}/>)}
                            </Stack>
                        </Checkbox.Group>}
                        <Checkbox
                            {...form.getInputProps('notify_buyer', {type: 'checkbox'})}
                            label={t`Send refund notification email`}
                            description={t`Customer will receive an email confirming the refund`}
                        />
                        <Paper radius="md" p="md" withBorder>
                            <Group justify="space-between">
                                <Text size="sm">{t`Refund amount`}</Text>
                                <Currency currency={order.currency} price={Number(form.values.amount) || 0}/>
                            </Group>
                            <Group justify="space-between">
                                <Text size="sm">{t`Tickets`}</Text>
                                <Text size="sm">
                                    {form.values.ticket_action === 'KEEP_VALID' && t`Keep all tickets valid`}
                                    {form.values.ticket_action === 'VOID_SELECTED' && t`Cancel selected tickets`}
                                    {form.values.ticket_action === 'VOID_ALL' && t`Cancel all tickets`}
                                </Text>
                            </Group>
                        </Paper>
                        <ModalFooter>
                            <Button variant="default" onClick={onClose}>{t`Cancel`}</Button>
                            <Button loading={mutation.isPending} type="submit" disabled={maximumRefundAmount === 0}
                                leftSection={isOffline ? <IconCash size={20}/> : <IconCreditCard size={20}/>}>
                                {isOffline ? t`Record Refund` : t`Process Refund`}
                            </Button>
                        </ModalFooter>
                    </Stack>
                </form>
            )}
        </Modal>
    );
};
