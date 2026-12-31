import React, {useState} from "react";
import {Link, useNavigate, useParams} from "react-router";
import {CheckoutContent} from "../../../layouts/Checkout/CheckoutContent";
import {CheckoutStepTitle} from "../../../layouts/Checkout/CheckoutStepTitle";
import {StripePaymentMethod} from "./PaymentMethods/Stripe";
import {OfflinePaymentMethod} from "./PaymentMethods/Offline";
import {Anchor, Button, Group, Text} from "@mantine/core";
import {IconBuildingBank, IconLock, IconWallet} from "@tabler/icons-react";
import {formatCurrency} from "../../../../utilites/currency.ts";
import {t, Trans} from "@lingui/macro";
import {useGetOrderPublic} from "../../../../queries/useGetOrderPublic.ts";
import {
    useTransitionOrderToOfflinePaymentPublic
} from "../../../../mutations/useTransitionOrderToOfflinePaymentPublic.ts";
import {useSelectOrderPaymentMethodPublic} from "../../../../mutations/useSelectOrderPaymentMethodPublic.ts";
import {Card} from "../../../common/Card";
import {InlineOrderSummary} from "../../../common/InlineOrderSummary";
import {RefundPolicy} from "../../../common/RefundPolicy";
import {showError} from "../../../../utilites/notifications.tsx";
import {getConfig} from "../../../../utilites/config.ts";
import classes from "./Payment.module.scss";
import {trackEvent, AnalyticsEvents} from "../../../../utilites/analytics.ts";
import {eventCheckoutPath} from "../../../../utilites/urlHelper.ts";
import {
    PaymentLinkActiveNotice,
    PaymentLinkEntryPoint,
    PaymentLinkModal,
    PaymentRequestNotice,
    usePaymentLinkModal,
} from "./PaymentLink";

const Payment = () => {
    const navigate = useNavigate();
    const {eventId, orderShortId} = useParams();
    const {data: order, isFetched: isOrderFetched, refetch: refetchOrder} = useGetOrderPublic(eventId, orderShortId, ['event']);
    const isLoading = !isOrderFetched;
    const checkoutEvent = order?.event;
    const [isPaymentLoading, setIsPaymentLoading] = useState(false);
    const [activePaymentMethod, setActivePaymentMethod] = useState<'STRIPE' | 'OFFLINE' | null>(null);
    const [submitHandler, setSubmitHandler] = useState<(() => Promise<void>) | null>(null);
    const [acknowledgedPolicy, setAcknowledgedPolicy] = useState<string | null>(null);
    const transitionOrderToOfflinePaymentMutation = useTransitionOrderToOfflinePaymentPublic();
    const selectPaymentMethodMutation = useSelectOrderPaymentMethodPublic();
    const paymentLinkModal = usePaymentLinkModal();
    const isPaymentLinkPayer = !!order?.is_payment_link_payer;
    const hasPaymentLink = !!order?.payment_link_url;
    const canCreatePaymentLink = !hasPaymentLink
        && !isPaymentLinkPayer
        && !!order?.is_payment_required
        && !!checkoutEvent?.settings?.payment_links_enabled
        && !!checkoutEvent?.settings?.payment_providers?.includes('OFFLINE')
        && !!checkoutEvent?.settings?.payment_providers?.includes('STRIPE');

    const isStripeEnabled = checkoutEvent?.settings?.payment_providers?.includes('STRIPE');
    const isOfflineEnabled = checkoutEvent?.settings?.payment_providers?.includes('OFFLINE');
    const isPayingLater = activePaymentMethod === 'OFFLINE';
    const refundPolicy = checkoutEvent?.refund_policy;
    const refundPolicyAcknowledged = !!refundPolicy?.trim() && acknowledgedPolicy === refundPolicy;
    const refundPolicyRequired = !!refundPolicy?.trim() && !!checkoutEvent?.require_refund_policy_acknowledgement;
    const canProceed = !refundPolicyRequired || refundPolicyAcknowledged;
    const canChangeFerries = order?.status === 'RESERVED' && !order.is_expired
        && !isPaymentLinkPayer && !!order.has_ferry_bookings;
    const ferryChangeLink = canChangeFerries && (
        <Anchor component={Link} to={eventCheckoutPath(eventId, orderShortId, 'details') + '?edit_ferries=1'}>
            {t`Change`}: {t`Ferry selections`}
        </Anchor>
    );

    React.useEffect(() => {
        if (isStripeEnabled) {
            setActivePaymentMethod('STRIPE');
        } else if (isOfflineEnabled) {
            setActivePaymentMethod('OFFLINE');
        } else {
            setActivePaymentMethod(null);
        }
    }, [isStripeEnabled, isOfflineEnabled]);

    React.useEffect(() => {
        window?.scrollTo(0, 0);
    }, []);

    React.useEffect(() => {
        if (order && (order.status === 'COMPLETED' || order.status === 'AWAITING_OFFLINE_PAYMENT')) {
            navigate(eventCheckoutPath(eventId, orderShortId, 'summary'), {replace: true});
        }
    }, [order?.status]);

    const handleParentSubmit = () => {
        if (submitHandler) {
            setIsPaymentLoading(true);
            submitHandler().finally(() => setIsPaymentLoading(false));
        }
    };

    const handleSubmit = async () => {
        if (!canProceed) return;
        if (activePaymentMethod === 'STRIPE') {
            handleParentSubmit();
        } else if (activePaymentMethod === 'OFFLINE') {
            setIsPaymentLoading(true);

            await transitionOrderToOfflinePaymentMutation.mutateAsync({
                eventId,
                orderShortId,
                refundPolicyAcknowledged,
            }, {
                onSuccess: () => {
                    const totalCents = Math.round((order?.total_gross || 0) * 100);
                    trackEvent(AnalyticsEvents.PURCHASE_COMPLETED_OFFLINE, { value: totalCents });
                    navigate(`/checkout/${eventId}/${orderShortId}/summary`);
                },
                onError: (error: any) => {
                    setIsPaymentLoading(false);
                    showError(error.response?.data?.message || t`Offline payment failed. Please try again or contact the event organizer.`);
                }
            });
        }
    };

    const handlePaymentMethodChange = async (paymentProvider: 'STRIPE' | 'OFFLINE') => {
        if (paymentProvider === activePaymentMethod || !eventId || !orderShortId) {
            return;
        }

        try {
            await selectPaymentMethodMutation.mutateAsync({eventId, orderShortId, paymentProvider});
            await refetchOrder();
            setSubmitHandler(null);
            setActivePaymentMethod(paymentProvider);
        } catch (error: any) {
            showError(error.response?.data?.message || t`Could not change payment method. Please try again.`);
        }
    };

    if (!isStripeEnabled && !isOfflineEnabled && isOrderFetched) {
        return (
            <CheckoutContent>
                <Card>
                    {t`No payment methods are currently available. Please contact the event organizer for assistance.`}
                </Card>
                {ferryChangeLink}
            </CheckoutContent>
        );
    }

    return (
        <>
            <CheckoutContent>
                {isPaymentLinkPayer
                    ? <CheckoutStepTitle title={t`Pay for this order`} subtitle={t`Review the order, then choose how to pay`}/>
                    : <CheckoutStepTitle title={t`Payment`} subtitle={isPayingLater ? t`Next: how to pay` : t`Next: review your order`}/>}

                {(checkoutEvent && order && isPaymentLinkPayer) && (
                    <PaymentRequestNotice order={order} event={checkoutEvent}/>
                )}

                {(checkoutEvent && order && hasPaymentLink && !isPaymentLinkPayer) && (
                    <PaymentLinkActiveNotice order={order} event={checkoutEvent} onShareClick={paymentLinkModal.open}/>
                )}

                {(checkoutEvent && order) && (
                    <InlineOrderSummary event={checkoutEvent} order={order} defaultExpanded={isPaymentLinkPayer}/>
                )}
                {ferryChangeLink}
                {(isStripeEnabled && isOfflineEnabled) && (
                    <>
                        <div className={classes.paymentMethodSelector}>
                            <Text size="sm" c="dimmed" className={classes.paymentMethodLabel}>
                                {t`Payment method`}
                            </Text>
                            <div className={classes.paymentMethodTabs}>
                                <button
                                    type="button"
                                    disabled={selectPaymentMethodMutation.isPending}
                                    className={`${classes.paymentMethodTab} ${activePaymentMethod === 'STRIPE' ? classes.active : ''}`}
                                    onClick={() => handlePaymentMethodChange('STRIPE')}
                                >
                                    <IconWallet size={18}/>
                                    <span>{t`Credit card`}</span>
                                </button>
                                <button
                                    type="button"
                                    disabled={selectPaymentMethodMutation.isPending}
                                    className={`${classes.paymentMethodTab} ${activePaymentMethod === 'OFFLINE' ? classes.active : ''}`}
                                    onClick={() => handlePaymentMethodChange('OFFLINE')}
                                >
                                    <IconBuildingBank size={18}/>
                                    <span>{t`PayMe / FPS / Bank transfer`}</span>
                                </button>
                            </div>
                        </div>
                        <Text size="sm" c="dimmed">{t`The order starts with the lower available total. Your total may change if you switch between Credit card and PayMe / FPS / Bank transfer.`}</Text>
                    </>
                )}

                {isOfflineEnabled && activePaymentMethod === 'OFFLINE' && (
                    <OfflinePaymentMethod
                        isPayer={isPaymentLinkPayer}
                        holdHours={checkoutEvent?.settings?.offline_payment_hold_hours ?? 24}
                        paymentDueAt={order?.payment_due_at}
                        timezone={checkoutEvent?.timezone ?? "UTC"}
                    />
                )}

                <RefundPolicy
                    policy={refundPolicy}
                    required={refundPolicyRequired}
                    acknowledged={refundPolicyAcknowledged}
                    onChange={acknowledged => {
                        setSubmitHandler(null);
                        setAcknowledgedPolicy(acknowledged ? refundPolicy ?? null : null);
                    }}
                />

                {isOrderFetched && checkoutEvent && isStripeEnabled && activePaymentMethod === 'STRIPE' && canProceed && (
                    <StripePaymentMethod enabled={true} setSubmitHandler={setSubmitHandler} refundPolicyAcknowledged={refundPolicyAcknowledged}/>
                )}

                <div className={classes.checkoutActions}>
                    <Button
                        className={classes.continueButton}
                        loading={isLoading || isPaymentLoading || selectPaymentMethodMutation.isPending}
                        disabled={!canProceed || (activePaymentMethod === 'STRIPE' && !submitHandler)}
                        onClick={handleSubmit}
                        data-testid={activePaymentMethod === 'OFFLINE' ? 'offline-payment-button' : undefined}
                    >
                        {isPayingLater ? t`Place order` : order?.is_payment_required ? (
                            <Group gap={8} wrap="nowrap">
                                <IconLock size={16}/>
                                <Text fw={600}>{t`Pay`} {formatCurrency(order.total_gross, order.currency)}</Text>
                            </Group>
                        ) : t`Complete Payment`}
                    </Button>
                    {(isPayingLater && order?.is_payment_required) && (
                        <Text className={classes.dueLater} data-testid="pay-later-amount">
                            {t`${formatCurrency(order.total_gross, order.currency)} due after you place your order`}
                        </Text>
                    )}
                    {canCreatePaymentLink && <PaymentLinkEntryPoint onClick={paymentLinkModal.open}/>}
                    {getConfig('VITE_TOS_URL') && (
                        <p className={classes.tosNotice}>
                            <Trans>
                                By continuing, you agree to the{' '}
                                <a
                                    href={getConfig('VITE_TOS_URL', 'https://hi.events/terms-of-service') as string}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {getConfig('VITE_APP_NAME', 'Hi.Events')} Terms of Service
                                </a>
                            </Trans>
                        </p>
                    )}
                </div>
            </CheckoutContent>
            {(checkoutEvent && order) && (
                <PaymentLinkModal
                    opened={paymentLinkModal.opened}
                    onClose={paymentLinkModal.close}
                    order={order}
                    event={checkoutEvent}
                />
            )}
        </>
    );
}

export default Payment;
