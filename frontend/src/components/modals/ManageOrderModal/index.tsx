import {GenericModalProps, IdParam, Product, QuestionAnswer} from "../../../types.ts";
import {useAccess} from "../../../hooks/useAccess.ts";
import {useParams} from "react-router";
import {useGetEvent} from "../../../queries/useGetEvent.ts";
import {useGetOrder} from "../../../queries/useGetOrder.ts";
import {OrderSummary} from "../../common/OrderSummary";
import {AttendeeList} from "../../common/AttendeeList";
import {t} from "@lingui/macro";
import {QuestionAndAnswerList} from "../../common/QuestionAndAnswerList";
import {ActionIcon, Anchor, Avatar, Button, CopyButton, Text, Textarea, TextInput, Tooltip} from "@mantine/core";
import {IconCheck, IconCopy} from "@tabler/icons-react";
import {EntityActionBar} from "../../common/EntityActions";
import {useOrderActions} from "../../../hooks/useOrderActions.tsx";
import {OrderStatusBadge} from "../../common/OrderStatusBadge";
import {useForm} from "@mantine/form";
import {useEffect, useState} from "react";
import {useMutation} from "@tanstack/react-query";
import {GET_EVENT_ORDERS_QUERY_KEY} from "../../../queries/useGetEventOrders.ts";
import {queryClient} from "../../../utilites/queryClient.ts";
import {useEditOrder} from "../../../mutations/useEditOrder";
import {useFormErrorResponseHandler} from "../../../hooks/useFormErrorResponseHandler";
import {showError, showSuccess} from "../../../utilites/notifications";
import {InputGroup} from "../../common/InputGroup";
import {InputLabelWithHelp} from "../../common/InputLabelWithHelp";
import {getInitials} from "../../../utilites/helpers.ts";
import {Currency} from "../../common/Currency";
import {formatDateWithLocale, prettyDate, relativeDate} from "../../../utilites/dates.ts";
import {formatAddress} from "../../../utilites/addressUtilities.ts";
import {capitalize} from "../../../utilites/stringHelper.ts";
import {getBoxOfficeTenderLabel} from "../../../ee/box-office/utilites/boxOfficeTender.ts";
import {getOrderItemCount} from "../../../utilites/orderItemCount.ts";
import classes from './ManageOrderModal.module.scss';
import {EditOrderPayload, orderClient} from "../../../api/order.client.ts";
import {
    DrawerStat,
    SideDrawer,
    SideDrawerFields,
    SideDrawerHeading,
    SideDrawerSection,
    SideDrawerStats
} from "../../common/SideDrawer";
import {WriteAccess} from "../../common/WriteAccess";
import {isGuestProduct} from "../../../utilites/products.ts";

interface ManageOrderModalProps {
    orderId: IdParam;
}

const FORM_ID = 'manage-order-form';

export const ManageOrderModal = ({onClose, orderId}: GenericModalProps & ManageOrderModalProps) => {
    const {eventId} = useParams();
    const {data: order, refetch: refetchOrder} = useGetOrder(eventId, orderId);
    const {data: event, data: {product_categories: productCategories} = {}} = useGetEvent(eventId);
    const products = productCategories?.flatMap(category => category.products);
    const [isEditing, setIsEditing] = useState(false);
    const [proofPreviewUrl, setProofPreviewUrl] = useState<string | null>(null);
    const [proofReason, setProofReason] = useState("");
    const [proofPreviewLoading, setProofPreviewLoading] = useState(false);
    const errorHandler = useFormErrorResponseHandler();
    const mutation = useEditOrder();
    const rejectProofMutation = useMutation({
        mutationFn: () => orderClient.rejectPaymentProof(eventId!, orderId, proofReason || null),
        onSuccess: () => {
            showSuccess(t`Payment proof rejected. The buyer has been emailed a new payment deadline.`);
            setProofReason("");
            setProofPreviewUrl(null);
            refetchOrder();
        },
        onError: () => showError(t`Could not reject payment proof`),
    });
    const [refundNote, setRefundNote] = useState("");
    const markRefundMutation = useMutation({
        mutationFn: () => orderClient.markAsRefunded(eventId!, orderId, refundNote || null),
        onSuccess: () => {
            showSuccess(t`Order marked as refunded`);
            setRefundNote("");
            refetchOrder();
            queryClient.invalidateQueries({queryKey: [GET_EVENT_ORDERS_QUERY_KEY, eventId]});
        },
        onError: () => showError(t`Could not mark order as refunded`),
    });
    const access = useAccess();
    const {getOrderActions, orderActionModals} = useOrderActions({
        eventId,
        onEdit: () => setIsEditing(true),
    });

    const form = useForm({
        initialValues: {
            first_name: "",
            last_name: "",
            email: "",
            notes: "",
        },
    });

    useEffect(() => {
        if (order) {
            form.initialize({
                first_name: order.first_name,
                last_name: order.last_name,
                email: order.email ?? "",
                notes: order.notes || "",
            });
        }
    }, [order]);

    useEffect(() => () => {
        if (proofPreviewUrl) URL.revokeObjectURL(proofPreviewUrl);
    }, [proofPreviewUrl]);

    if (!order || !event) {
        return <SideDrawer opened={true} onClose={onClose} loading/>;
    }

    const handleSubmit = (values: EditOrderPayload) => {
        mutation.mutate(
            {
                eventId,
                orderId,
                payload: values,
            },
            {
                onSuccess: () => {
                    showSuccess(t`Successfully updated order`);
                    setIsEditing(false);
                },
                onError: (error) => errorHandler(form, error),
            }
        );
    };

    const handleCancelEdit = () => {
        form.reset();
        setIsEditing(false);
    };

    const buyerName = `${order.first_name} ${order.last_name}`;
    const questionAnswers = order.question_answers ?? [];
    const attendees = (order.attendees ?? []).filter(attendee => isGuestProduct(attendee.product));
    const occurrences = Array.from(
        new Map((order.order_items ?? [])
            .filter(item => item.event_occurrence)
            .map(item => [item.event_occurrence!.id, item.event_occurrence!])).values()
    );

    const canViewFinancials = access.can('VIEW_FINANCIALS');

    const showPaymentProof = async () => {
        if (!order) return;
        setProofPreviewLoading(true);
        try {
            const blob = await orderClient.downloadPaymentProof(eventId!, orderId);
            const url = URL.createObjectURL(blob);
            if (['heic', 'heif'].includes(order.payment_proof_file_type?.toLowerCase() ?? '')) {
                const link = document.createElement('a');
                link.href = url;
                link.download = `payment-proof.${order.payment_proof_file_type}`;
                link.click();
                window.setTimeout(() => URL.revokeObjectURL(url), 1000);
            } else {
                setProofPreviewUrl(url);
            }
        } catch {
            showError(t`Could not load payment proof`);
        } finally {
            setProofPreviewLoading(false);
        }
    };
    const stats: DrawerStat[] = [
        ...(canViewFinancials ? [{
            label: t`Total`,
            value: <Currency currency={order.currency} price={order.total_gross}/>,
        }] : []),
        {
            label: t`Items`,
            value: (order.order_items ?? []).reduce((total, item) =>
                total + getOrderItemCount(item), 0),
        },
        ...(order.active_attendees_count != null ? [{
            label: `${t`Attendees`} (${t`Active`})`,
            value: order.active_attendees_count,
        }] : []),
        {
            label: t`Status`,
            value: <OrderStatusBadge order={order} variant="light"/>,
        },
        {
            label: t`Placed`,
            value: (
                <Tooltip label={prettyDate(order.created_at, event.timezone)} position="bottom" withArrow>
                    <span>{relativeDate(order.created_at)}</span>
                </Tooltip>
            ),
        },
    ];

    const operatorName = order.box_office_operator_name;
    const offlinePaymentNote = order.offline_payment_note;
    const proofMethod = order.payment_proof_method;
    const proofReference = order.payment_proof_reference;
    const proofNote = order.payment_proof_note;
    const paymentLinkRelativeDate = order.payment_link_created_at
        ? relativeDate(order.payment_link_created_at)
        : null;
    const fields: DrawerStat[] = [
        {
            label: t`Email`,
            value: order.email
                ? <Anchor href={'mailto:' + order.email} target="_blank">{order.email}</Anchor>
                : t`No email provided`,
        },
        ...(occurrences.length > 0 ? [{
            label: occurrences.length === 1 ? t`Occurrence` : t`Occurrences`,
            value: occurrences.map(occurrence => (
                <div key={occurrence.id}>
                    {formatDateWithLocale(occurrence.start_date, 'shortDate', event.timezone)}
                    {' '}
                    {formatDateWithLocale(occurrence.start_date, 'timeOnly', event.timezone)}
                    {occurrence.label && ` · ${occurrence.label}`}
                </div>
            )),
        }] : []),
        ...(order.box_office_id ? [{
            label: t`Sold via`,
            value: operatorName ? t`Box office · ${operatorName}` : t`Box office`,
        }, {
            label: t`Tender`,
            value: getBoxOfficeTenderLabel(order.box_office_tender) ?? t`Unpaid`,
        }] : order.payment_provider ? [{
            label: t`Payment provider`,
            value: capitalize(order.payment_provider),
        }] : []),
        ...(order.box_office_tender === 'CASH' && order.box_office_amount_tendered != null ? [{
            label: t`Cash tendered`,
            value: (
                <>
                    <Currency currency={order.currency} price={order.box_office_amount_tendered}/>
                    {(order.box_office_change_due ?? 0) > 0 && (
                        <> · {t`Change`} <Currency currency={order.currency} price={order.box_office_change_due ?? 0}/></>
                    )}
                </>
            ),
        }] : []),
        ...(order.box_office_reference ? [{
            label: t`Reference`,
            value: order.box_office_reference,
        }] : []),
        ...(order.offline_payment_reported_at ? [{
            label: t`Payment reported by buyer`,
            value: (
                <>
                    <Tooltip label={prettyDate(order.offline_payment_reported_at, event.timezone)} position="bottom" withArrow>
                        <span>{relativeDate(order.offline_payment_reported_at)}</span>
                    </Tooltip>
                    {offlinePaymentNote && <div>{t`Note`}: {offlinePaymentNote}</div>}
                </>
            ),
        }] : []),
        ...(canViewFinancials && order.payment_proof_submitted_at ? [{
            label: t`Payment proof submitted`,
            value: (
                <>
                    <Tooltip label={prettyDate(order.payment_proof_submitted_at, event.timezone)} position="bottom" withArrow>
                        <span>{relativeDate(order.payment_proof_submitted_at)}</span>
                    </Tooltip>
                    {proofMethod && <div>{t`Method`}: {proofMethod}</div>}
                    {proofReference && <div>{t`Reference`}: {proofReference}</div>}
                    {proofNote && <div>{t`Note`}: {proofNote}</div>}
                </>
            ),
        }] : []),
        ...(order.payment_link_created_at ? [{
            label: t`Payment link`,
            value: (
                <Tooltip label={prettyDate(order.payment_link_created_at, event.timezone)} position="bottom" withArrow>
                    <span>{t`Created`} {paymentLinkRelativeDate}</span>
                </Tooltip>
            ),
        }] : []),
        ...(order.promo_code ? [{
            label: t`Promo code`,
            value: order.promo_code,
        }] : []),
        ...(order.total_refunded > 0 ? [{
            label: t`Total refunded`,
            value: <Currency currency={order.currency} price={order.total_refunded}/>,
        }] : []),
        ...(order.pending_refund_amount != null ? [{
            label: t`Pending refund`,
            value: <Currency currency={order.currency} price={order.pending_refund_amount}/>,
        }] : []),
        ...(order.address ? [{
            label: t`Address`,
            value: formatAddress(order.address),
        }] : []),
    ];

    const header = (
        <SideDrawerHeading
            media={(
                <Avatar size={42} radius="xl" variant="light" color="primary">
                    {getInitials(buyerName)}
                </Avatar>
            )}
            title={(
                <>
                    <span className={classes.reference}>{order.public_id}</span>
                    <CopyButton value={String(order.public_id)}>
                        {({copied, copy}) => (
                            <Tooltip label={copied ? t`Copied` : t`Copy`} position="bottom" withArrow>
                                <ActionIcon
                                    variant="subtle"
                                    color="gray"
                                    size="sm"
                                    radius="xl"
                                    aria-label={t`Copy`}
                                    onClick={copy}
                                >
                                    {copied ? <IconCheck size={14}/> : <IconCopy size={14}/>}
                                </ActionIcon>
                            </Tooltip>
                        )}
                    </CopyButton>
                </>
            )}
            subtitle={(
                <>
                    <span>{buyerName}</span>
                    {order.email && (
                        <>
                            <span className={classes.separator}>·</span>
                            <span className={classes.email}>{order.email}</span>
                        </>
                    )}
                </>
            )}
        />
    );

    const footer = isEditing && (
        <>
            <Button variant="default" onClick={handleCancelEdit}>
                {t`Cancel`}
            </Button>
            <Button type="submit" form={FORM_ID} loading={mutation.isPending}>
                {t`Save Changes`}
            </Button>
        </>
    );

    return (
        <SideDrawer
            opened={true}
            onClose={onClose}
            header={header}
            footer={footer}
        >
            {isEditing ? (
                <form id={FORM_ID} onSubmit={form.onSubmit(handleSubmit)} className={classes.form}>
                    <InputGroup>
                        <TextInput
                            {...form.getInputProps("first_name")}
                            label={t`First name`}
                            placeholder={t`Homer`}
                            required
                        />
                        <TextInput
                            {...form.getInputProps("last_name")}
                            label={t`Last name`}
                            placeholder={t`Simpson`}
                            required={!order.box_office_id}
                        />
                    </InputGroup>
                    <TextInput
                        {...form.getInputProps("email")}
                        label={t`Email address`}
                        placeholder="homer@simpson.com"
                        required={!order.box_office_id}
                    />
                    <Textarea
                        label={
                            <InputLabelWithHelp
                                label={t`Notes`}
                                helpText={t`Add any notes about the order. These will not be visible to the customer.`}
                            />
                        }
                        {...form.getInputProps("notes")}
                        placeholder={t`Add any notes about the order...`}
                        minRows={3}
                        maxRows={6}
                        autosize
                    />
                </form>
            ) : (
                <>
                    <SideDrawerStats stats={stats}/>

                    <div className={classes.actions}>
                        <EntityActionBar actions={getOrderActions(order)}/>
                    </div>

                    <SideDrawerSection title={t`Details`}>
                        <SideDrawerFields fields={fields}/>
                    </SideDrawerSection>

                    {access.can('ISSUE_REFUNDS')
                        && ['REFUND_PENDING', 'REFUND_FAILED'].includes(order.refund_status ?? '')
                        && (order.payment_provider === 'OFFLINE' || order.is_manually_created)
                        && (
                            <SideDrawerSection title={t`Manual refund`}>
                                <Text size="sm">
                                    {t`Refund pending`}: <Currency currency={order.currency} price={order.pending_refund_amount ?? 0}/>
                                </Text>
                                <WriteAccess>
                                    <Textarea
                                        mt="md"
                                        label={t`Refund note or reference (optional)`}
                                        value={refundNote}
                                        onChange={(event) => setRefundNote(event.currentTarget.value)}
                                        maxLength={500}
                                    />
                                    <Button
                                        mt="sm"
                                        loading={markRefundMutation.isPending}
                                        onClick={() => markRefundMutation.mutate()}
                                    >
                                        {t`Mark as refunded`}
                                    </Button>
                                </WriteAccess>
                            </SideDrawerSection>
                        )}

                    {order.payment_proof_submitted_at && (canViewFinancials || access.can('ISSUE_REFUNDS')) && (
                        <SideDrawerSection title={t`Payment proof`}>
                            {canViewFinancials && (
                                <>
                                    <Text size="sm">{t`Payment method`}: {order.payment_proof_method}</Text>
                                    {order.payment_proof_reference && (
                                        <Text size="sm">{t`Transfer reference (optional)`}: {order.payment_proof_reference}</Text>
                                    )}
                                    {order.payment_proof_note && (
                                        <Text size="sm">{t`Note (optional)`}: {order.payment_proof_note}</Text>
                                    )}
                                    <Text size="sm">
                                        {t`Payment proof submitted`}: {formatDateWithLocale(order.payment_proof_submitted_at, 'fullDateTime', event.timezone)}
                                    </Text>
                                    <Button loading={proofPreviewLoading} onClick={showPaymentProof} variant="default">
                                        {['heic', 'heif'].includes(order.payment_proof_file_type?.toLowerCase() ?? '')
                                            ? t`Download payment proof`
                                            : t`Preview uploaded proof`}
                                    </Button>
                                    {['heic', 'heif'].includes(order.payment_proof_file_type?.toLowerCase() ?? '') && (
                                        <Text size="sm" c="dimmed">
                                            {t`Preview isn't supported in this browser. Download the file to view it.`}
                                        </Text>
                                    )}
                                    {proofPreviewUrl && !['heic', 'heif'].includes(order.payment_proof_file_type?.toLowerCase() ?? '') && (
                                        order.payment_proof_file_type === 'pdf'
                                            ? <iframe title={t`Payment proof`} src={proofPreviewUrl} sandbox="" width="100%" height="480"/>
                                            : <img src={proofPreviewUrl} alt={t`Payment proof`} style={{maxWidth: "100%"}}/>
                                    )}
                                </>
                            )}
                            {access.can('ISSUE_REFUNDS') && order.status === 'AWAITING_OFFLINE_PAYMENT' && (
                                <WriteAccess>
                                    <>
                                        <Textarea
                                            mt="md"
                                            label={t`Rejection reason (optional)`}
                                            value={proofReason}
                                            onChange={(event) => setProofReason(event.currentTarget.value)}
                                            maxLength={500}
                                        />
                                        <Button
                                            mt="sm"
                                            color="red"
                                            loading={rejectProofMutation.isPending}
                                            onClick={() => rejectProofMutation.mutate()}
                                        >
                                            {t`Reject proof and request re-upload`}
                                        </Button>
                                    </>
                                </WriteAccess>
                            )}
                        </SideDrawerSection>
                    )}

                    {canViewFinancials && (
                        <SideDrawerSection title={t`Order Summary`} surface>
                            <OrderSummary event={event} order={order}/>
                        </SideDrawerSection>
                    )}

                    {order.notes && (
                        <SideDrawerSection title={t`Notes`}>
                            <Text size="sm" className={classes.notes}>{order.notes}</Text>
                        </SideDrawerSection>
                    )}

                    {attendees.length > 0 && (
                        <SideDrawerSection title={t`Attendees`} count={attendees.length}>
                            <AttendeeList
                                refetchOrder={refetchOrder}
                                order={order}
                                products={products as Product[]}
                                questionAnswers={questionAnswers}
                            />
                        </SideDrawerSection>
                    )}

                    {questionAnswers.length > 0 && (
                        <SideDrawerSection title={t`Questions & Answers`} count={questionAnswers.length}>
                            <QuestionAndAnswerList
                                onEditAnswer={refetchOrder}
                                questionAnswers={questionAnswers as QuestionAnswer[]}
                            />
                        </SideDrawerSection>
                    )}
                </>
            )}

            {orderActionModals}
        </SideDrawer>
    );
};
