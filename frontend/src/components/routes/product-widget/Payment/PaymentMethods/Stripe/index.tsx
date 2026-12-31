import {useParams} from "react-router";
import {useCreateStripePaymentIntent} from "../../../../../../queries/useCreateStripePaymentIntent.ts";
import {useEffect, useState} from "react";
import {loadStripe, Stripe} from "@stripe/stripe-js";
import {useGetEventPublic} from "../../../../../../queries/useGetEventPublic.ts";
import {useGetOrderPublic} from "../../../../../../queries/useGetOrderPublic.ts";
import {CheckoutContent} from "../../../../../layouts/Checkout/CheckoutContent";
import {HomepageInfoMessage} from "../../../../../common/HomepageInfoMessage";
import {t} from "@lingui/macro";
import {eventCheckoutPath, eventHomepagePath} from "../../../../../../utilites/urlHelper.ts";
import {LoadingMask} from "../../../../../common/LoadingMask";
import {Elements} from "@stripe/react-stripe-js";
import StripeCheckoutForm from "../../../../../forms/StripeCheckoutForm";
import {Event} from "../../../../../../types.ts";
import {validateThemeSettings} from "../../../../../../utilites/themeUtils.ts";
import {isAxiosError} from "axios";

interface StripePaymentMethodProps {
    enabled: boolean;
    setSubmitHandler: (submitHandler: () => () => Promise<void>) => void;
    refundPolicyAcknowledged: boolean;
}

export const StripePaymentMethod = ({enabled, setSubmitHandler, refundPolicyAcknowledged}: StripePaymentMethodProps) => {
    const {eventId, orderShortId} = useParams();
    const {
        data: stripeData,
        isFetched: isStripeFetched,
        error: stripePaymentIntentError
    } = useCreateStripePaymentIntent(eventId, orderShortId, refundPolicyAcknowledged);
    const [stripePromise, setStripePromise] = useState<Promise<Stripe | null>>();
    const {data: event} = useGetEventPublic(eventId);
    const {data: order, refetch: refetchOrder} = useGetOrderPublic(eventId, orderShortId, ['event']);

    useEffect(() => {
        if (stripeData?.client_secret) {
            void refetchOrder();
        }
    }, [stripeData?.client_secret, refetchOrder]);

    useEffect(() => {
        if (!stripeData?.client_secret || !stripeData?.public_key) {
            return;
        }

        const stripeAccount = stripeData?.account_id;
        const options = stripeAccount ? {
            stripeAccount: stripeAccount
        } : {};

        setStripePromise(loadStripe(stripeData.public_key, options));
    }, [stripeData]);

    if (!enabled) {
        return (
            <CheckoutContent>
                <HomepageInfoMessage
                    status="warning"
                    message={t`Payments not available`}
                    subtitle={t`Stripe payments are not enabled for this event.`}
                    link={eventHomepagePath(event as Event)}
                    linkText={t`Return to Event`}
                />
            </CheckoutContent>
        );
    }

    if (stripePaymentIntentError && event) {
        const isValidationError = isAxiosError(stripePaymentIntentError)
            && stripePaymentIntentError.response?.status === 422 && !!order && !order.is_payment_link_payer;
        return (
            <CheckoutContent>
                <HomepageInfoMessage
                    status="error"
                    message={(isAxiosError(stripePaymentIntentError) && stripePaymentIntentError.response?.data?.message) || t`Something went wrong`}
                    subtitle={isValidationError ? t`Something went wrong. Please try again.` : t`Please restart the checkout process.`}
                    link={isValidationError
                        ? eventCheckoutPath(eventId, orderShortId, 'details') + '?edit_ferries=1'
                        : eventHomepagePath(event)}
                    linkText={isValidationError ? t`Ferry selections` : t`Return to Event`}
                />
            </CheckoutContent>
        );
    }

    if (!isStripeFetched) {
        return <LoadingMask/>;
    }

    const themeSettings = validateThemeSettings(event?.settings?.homepage_theme_settings);
    const stripeTheme = themeSettings.mode === 'dark' ? 'night' : 'stripe';

    return (
        <>
            {(!stripePromise) && <LoadingMask/>}

            {(isStripeFetched && stripeData?.client_secret && stripePromise) && (
                <Elements options={{
                    clientSecret: stripeData?.client_secret,
                    loader: 'always',
                    appearance: {
                        theme: stripeTheme,
                        variables: {
                            colorPrimary: themeSettings.accent,
                        },
                    },
                }} stripe={stripePromise}>
                    <StripeCheckoutForm setSubmitHandler={setSubmitHandler} clientSecret={stripeData.client_secret} refundPolicyAcknowledged={refundPolicyAcknowledged}/>
                </Elements>
            )}
        </>
    );
}
