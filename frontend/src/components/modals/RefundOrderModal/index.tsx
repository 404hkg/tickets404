import {Button, Checkbox, Group, LoadingOverlay, NumberInput, Paper, Stack, Text, Title} from "@mantine/core";
import {GenericModalProps, IdParam, Order} from "../../../types.ts";
import {useForm} from "@mantine/form";
import {useParams} from "react-router";
import {useGetOrder} from "../../../queries/useGetOrder.ts";
import {useEffect, useRef} from "react";
import {useRefundOrder} from "../../../mutations/useRefundOrder.ts";
import {RefundOrderPayload} from "../../../api/order.client.ts";
import {useFormErrorResponseHandler} from "../../../hooks/useFormErrorResponseHandler.tsx";
import {IconCash, IconCreditCard} from "@tabler/icons-react";
import {Callout} from "../../common/Callout";
import {showSuccess} from "../../../utilites/notifications.tsx";
import {Modal} from "../../common/Modal";
import classes from './RefundOrderModal.module.scss';
import {t} from "@lingui/macro";
import {isOfflineOrder} from "../../../utilites/orderHelper.ts";
import {isZeroDecimalCurrency, minorUnitFactor, plainAmount} from "../../../utilites/currency.ts";
import {getClientLocale, toIntlLocale} from "../../../locales.ts";

interface RefundOrderModalProps extends GenericModalProps {
    orderId: IdParam;
}

const refundAmounts = (order: Order) => {
    const factor = minorUnitFactor(order.currency);
    const remaining = Math.max(0, Math.round(order.total_gross * factor) - Math.round(order.total_refunded * factor));
    const fee = Math.min(remaining, Math.max(0, Math.round((order.refund_processing_fee ?? order.total_fee ?? 0) * factor)));
    return {remaining: remaining / factor, fee: fee / factor, subtotal: (remaining - fee) / factor};
};

export const RefundOrderModal = ({onClose, orderId}: RefundOrderModalProps) => {
    const {eventId} = useParams();
    const {data: order} = useGetOrder(eventId, orderId);
    const mutation = useRefundOrder();
    const formErrorResponseHandler = useFormErrorResponseHandler();
    const initializedOrderId = useRef<IdParam>(undefined);
    const form = useForm({
        initialValues: {
            amount: 0,
            notify_buyer: false,
            cancel_order: false,
            include_processing_fee: false,
        },
        validate: {
            amount: (value, values) => {
                if (!order) return t`Enter a valid refund amount`;
                const {remaining, subtotal} = refundAmounts(order);
                const maximum = values.include_processing_fee ? remaining : subtotal;
                const amount = Number(value);
                const factor = minorUnitFactor(order.currency);
                return Number.isFinite(amount) && amount >= 1 / factor && amount <= maximum
                    && Math.abs(amount * factor - Math.round(amount * factor)) < 1e-8
                    ? null : t`Enter a valid refund amount`;
            },
        },
    });
    const isRefundPending = order?.refund_status === 'REFUND_PENDING';
    const isRefunded = order?.refund_status === 'REFUNDED';

    useEffect(() => {
        if (!order || initializedOrderId.current === order.id) {
            return;
        }
        initializedOrderId.current = order.id;
        form.setFieldValue('amount', refundAmounts(order).subtotal);
    }, [order, form]);

    if (!order) {
        return <LoadingOverlay visible/>;
    }

    const handleSubmit = (values: RefundOrderPayload) => mutation.mutate({
            eventId: eventId,
            orderId: orderId,
            refundData: {
                amount: Number(values.amount),
                notify_buyer: values.notify_buyer,
                cancel_order: values.cancel_order,
                include_processing_fee: values.include_processing_fee,
            },
        },
        {
            onSuccess: () => {
                showSuccess(isOfflineOrder(order) ? t`Refund recorded successfully.` : t`Your refund is processing.`)
                form.reset();
                onClose();
            },
            onError: (error) => {
                formErrorResponseHandler(form, error);
            }
        }
    );

    const modalForm = () => {
        const {remaining: remainingAmount, fee, subtotal} = refundAmounts(order);
        const maximumAmount = form.values.include_processing_fee ? remainingAmount : subtotal;
        const decimals = isZeroDecimalCurrency(order.currency) ? 0 : 2;
        const formatAmount = (value: number) => new Intl.NumberFormat(toIntlLocale(getClientLocale()), {
            style: 'currency', currency: order.currency, minimumFractionDigits: decimals, maximumFractionDigits: decimals,
        }).format(value);
        const currentAmount = Math.max(0, Number(form.values.amount) || 0);
        const includedFee = form.values.include_processing_fee ? Math.min(fee, Math.max(0, currentAmount - subtotal)) : 0;
        const isPartialRefund = form.values.amount < remainingAmount;
        const isOffline = isOfflineOrder(order);

        return (
            <form onSubmit={form.onSubmit(handleSubmit)}>
                <Stack gap="md">
                    {isOffline && (
                        <Callout variant="warning">
                            {t`This order was paid offline. Refunding it will only update your reporting — you will need to return the payment to the customer yourself.`}
                        </Callout>
                    )}
                    <Paper radius="md" p="md" withBorder>
                        <Stack gap="sm">
                            <Group justify="space-between">
                                <Text size="sm" c="dimmed">{t`Subtotal`}</Text>
                                <Text size="sm">{formatAmount(order.total_before_additions)}</Text>
                            </Group>
                            <Group justify="space-between">
                                <Text size="sm" c="dimmed">{t`Order Total`}</Text>
                                <Text size="lg" fw={600}>
                                    {formatAmount(order.total_gross)}
                                </Text>
                            </Group>
                            {order.total_refunded > 0 && (
                                <Group justify="space-between">
                                    <Text size="sm" c="dimmed">{t`Already Refunded`}</Text>
                                    <Text size="lg" c="red">
                                        -{formatAmount(order.total_refunded)}
                                    </Text>
                                </Group>
                            )}
                            <Group justify="space-between" className={classes.remainingRow}>
                                <Text size="sm" fw={500}>{t`Available to Refund`}</Text>
                                <Text size="lg" fw={700}>
                                    {formatAmount(remainingAmount)}
                                </Text>
                            </Group>
                            <Group justify="space-between">
                                <Text size="sm" c="dimmed">{t`Remaining amount excluding processing fee`}</Text>
                                <Text size="sm">{formatAmount(subtotal)}</Text>
                            </Group>
                            <Group justify="space-between">
                                <Text size="sm" c="dimmed">{t`Refund excluding processing fee`}</Text>
                                <Text size="sm">{formatAmount(currentAmount - includedFee)}</Text>
                            </Group>
                            <Group justify="space-between">
                                <Text size="sm" c="dimmed">{form.values.include_processing_fee ? t`Processing fee (included)` : t`Processing fee (retained)`}</Text>
                                <Text size="sm">{formatAmount(form.values.include_processing_fee ? includedFee : fee)}</Text>
                            </Group>
                            <Group justify="space-between">
                                <Text size="sm" fw={500}>{t`Total refund`}</Text>
                                <Text size="sm" fw={600}>{formatAmount(Number.isFinite(currentAmount) ? currentAmount : 0)}</Text>
                            </Group>
                        </Stack>
                    </Paper>

                    <NumberInput
                        size="md"
                        max={maximumAmount}
                        min={1 / minorUnitFactor(order.currency)}
                        decimalScale={decimals}
                        fixedDecimalScale
                        {...form.getInputProps('amount')}
                        label={t`Refund amount`}
                        placeholder={plainAmount(maximumAmount, order.currency)}
                        description={isPartialRefund ? t`Partial refund` : t`Full refund`}
                        leftSection={<IconCash size={20}/>}
                        rightSectionWidth={50}
                        rightSection={<Text size="sm" c="dimmed">{order.currency}</Text>}
                        required
                        styles={{
                            input: {
                                fontWeight: 600,
                                fontSize: '1.1rem'
                            }
                        }}
                    />
                    <Stack gap="xs">
                        <Checkbox
                            checked={form.values.include_processing_fee}
                            onChange={(event) => {
                                const checked = event.currentTarget.checked;
                                form.setFieldValue('include_processing_fee', checked);
                                form.setFieldValue('amount', checked ? remainingAmount : subtotal);
                                form.clearFieldError('amount');
                            }}
                            label={t`Include processing fee in refund`}
                        />
                        {order.email && (
                            <Checkbox
                                {...form.getInputProps('notify_buyer', {type: 'checkbox'})}
                                label={t`Send refund notification email`}
                                description={t`Customer will receive an email confirming the refund`}
                            />
                        )}

                        {order.status !== 'CANCELLED' && (
                            <Checkbox
                                {...form.getInputProps('cancel_order', {type: 'checkbox'})}
                                label={t`Also cancel this order`}
                                description={t`Cancel all products and release them back to the pool`}
                            />
                        )}
                    </Stack>

                    {(isPartialRefund && Number(form.values.amount) > 0) && (
                        <Callout variant="info">
                            {t`You are issuing a partial refund. The customer will be refunded ${plainAmount(form.values.amount, order.currency)} ${order.currency}.`}
                        </Callout>
                    )}

                    <Button
                        loading={mutation.isPending}
                        disabled={maximumAmount === 0}
                        fullWidth
                        size="md"
                        type={'submit'}
                        leftSection={isOffline ? <IconCash size={20}/> : <IconCreditCard size={20}/>}
                    >
                        {isOffline ? t`Record Refund` : t`Process Refund`}
                    </Button>
                </Stack>
            </form>);
    };

    const CannotRefund = ({message}: { message: string }) => {
        return (
            <Stack gap="md">
                <Callout variant="info">
                    {message}
                </Callout>
                <Button fullWidth onClick={onClose} variant="light">{t`Close`}</Button>
            </Stack>
        )
    }

    const getModalBody = () => {
        if (isRefundPending) {
            return <CannotRefund
                message={t`There is a refund pending. Please wait for it to complete before requesting another refund.`}/>
        }

        if (isRefunded) {
            return <CannotRefund message={t`This order has already been refunded.`}/>
        }

        return modalForm();
    }

    return (
        <Modal
            opened
            onClose={onClose}
            heading={
                <Group gap="xs">
                    <IconCreditCard size={24}/>
                    <Title order={4}>{t`Refund Order ${order?.public_id || ''}`}</Title>
                </Group>
            }
            size="md"
            padding={'lg'}
            overlayProps={{
                opacity: 0.55,
                blur: 3,
            }}
        >
            {getModalBody()}
        </Modal>
    )
};
