import {useMutation, useQueryClient} from "@tanstack/react-query";
import {FinaliseOrderPayload, orderClientPublic} from "../../../../api/order.client.ts";
import {useNavigate, useParams, useSearchParams} from "react-router";
import {
    Button,
    Checkbox,
    NativeSelect,
    Radio,
    Skeleton,
    Stack,
    Switch,
    Text,
    TextInput,
    Tooltip
} from "@mantine/core";
import {IconArrowRight, IconCheck, IconCircleCheck, IconCircleX, IconClock} from "@tabler/icons-react";
import {t, Trans} from "@lingui/macro";
import {useForm} from "@mantine/form";
import {notifications} from "@mantine/notifications";
import {GET_ORDER_PUBLIC_QUERY_KEY, useGetOrderPublic} from "../../../../queries/useGetOrderPublic.ts";
import {useGetEventPublic} from "../../../../queries/useGetEventPublic.ts";
import {useGetEventQuestionsPublic} from "../../../../queries/useGetEventQuestionsPublic.ts";
import {CheckoutOrderQuestions, CheckoutProductQuestions, LockedFields} from "../../../common/CheckoutQuestion";
import {Event, IdParam, Order, Question} from "../../../../types.ts";
import {useEffect, useState} from "react";
import {InputGroup} from "../../../common/InputGroup";
import {Card} from "../../../common/Card";
import {CheckoutContent} from "../../../layouts/Checkout/CheckoutContent";
import {CheckoutStepTitle} from "../../../layouts/Checkout/CheckoutStepTitle";
import {getConfig} from "../../../../utilites/config.ts";
import {HomepageInfoMessage} from "../../../common/HomepageInfoMessage";
import {InlineOrderSummary} from "../../../common/InlineOrderSummary";
import {eventCheckoutPath, eventHomepagePath} from "../../../../utilites/urlHelper.ts";
import {showInfo} from "../../../../utilites/notifications.tsx";
import {getEmbedMode} from "../../../../utilites/iframeResize.ts";
import countries from "../../../../../data/countries.json";
import classes from "./CollectInformation.module.scss";
import {trackEvent, AnalyticsEvents} from "../../../../utilites/analytics.ts";
import {clearWaitlistJoinedForEvent} from "../../../../hooks/useWaitlistJoined.ts";
import {useCheckoutPrefill, CheckoutPrefill} from "../../../../hooks/useCheckoutPrefill.ts";
import {UserGeneratedContent} from "../../../common/UserGeneratedContent";
import {answersByQuestionId, findDisqualifyingQuestion, indexQuestions} from "../../../../utilites/questionLogic.ts";
import {useGetCheckoutRequirements} from "../../../../queries/useGetCheckoutRequirements.ts";
import {CheckoutFerries, ferrySelectionsValid, FerryBackupSelections, FerrySelections, FerryWaitlistSelections} from "./CheckoutFerries.tsx";
import {missingPendingBackupChoices} from "./ferrySailingSelections.ts";
import {isGuestProduct} from "../../../../utilites/products.ts";
import {RefundPolicy} from "../../../common/RefundPolicy";

const LoadingSkeleton = () =>
    (
        <CheckoutContent>
            <Skeleton mb={20} height={200}/>
            <Skeleton mb={20} height={200}/>
            <Skeleton mb={20} height={200}/>
        </CheckoutContent>
    );

interface IneligibleAnswer {
    question: Question;
    scope: 'order' | number;
}

export const CollectInformation = () => {
    const {eventId, orderShortId} = useParams();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [searchParams] = useSearchParams();
    const isFromWaitlist = searchParams.get('waitlist') === 'true';
    const editingFerries = searchParams.get('edit_ferries') === '1';
    const {prefill, lock} = useCheckoutPrefill();
    const isLocked = (field: keyof CheckoutPrefill) => lock && prefill[field] !== undefined;
    const {
        isFetched: isOrderFetched,
        isFetching: isOrderFetching,
        data: order,
        data: {order_items: orderItems} = {},
        isError: isOrderError,
        error: orderError,
    } = useGetOrderPublic(eventId, orderShortId, ['event']);
    const orderOccurrenceIds = Array.from(new Set(
        (orderItems ?? []).map(item => item.event_occurrence_id).filter((id): id is number => id != null)
    ));
    const orderOccurrenceId = orderOccurrenceIds.length === 1 ? orderOccurrenceIds[0] : null;
    const {
        data: event,
        data: {product_categories: productCategories} = {},
        isFetched: isEventFetched,
        isError: isEventError,
    } = useGetEventPublic(eventId, isOrderFetched, !!order?.promo_code, order?.promo_code ?? null, orderOccurrenceId);
    const {
        data: questions,
        isFetched: isQuestionsFetched,
        isError: isQuestionsError
    } = useGetEventQuestionsPublic(eventId);
    const productQuestions = questions?.filter(question => question.belongs_to === "PRODUCT");
    const orderQuestions = questions?.filter(question => question.belongs_to === "ORDER");
    const products = productCategories?.flatMap(category => category.products);
    const requireBillingAddress = event?.settings?.require_billing_address;
    const isPerOrderCollection = event?.settings?.attendee_details_collection_method === 'PER_ORDER';
    const [copyOption, setCopyOption] = useState<'none' | 'first' | 'all'>('none');
    const [individualDetails, setIndividualDetails] = useState(false);
    const [individualEmails, setIndividualEmails] = useState(false);
    const [ferrySelections, setFerrySelections] = useState<FerrySelections>({});
    const [ferryBackupSelections, setFerryBackupSelections] = useState<FerryBackupSelections>({});
    const [ferryWaitlistSelections, setFerryWaitlistSelections] = useState<FerryWaitlistSelections>({});
    const [ruleStep, setRuleStep] = useState(-1);
    const [agreedRuleIds, setAgreedRuleIds] = useState<number[]>([]);
    const [confirmationPhrase, setConfirmationPhrase] = useState('');
    const [ruleConfirmationPhrases, setRuleConfirmationPhrases] = useState<Record<number, string>>({});
    const [quizAnswers, setQuizAnswers] = useState<Record<number, number>>({});
    const [willShareRules, setWillShareRules] = useState(false);
    const [checkoutErrors, setCheckoutErrors] = useState<string[]>([]);
    const [acknowledgedPolicy, setAcknowledgedPolicy] = useState<string | null>(null);
    const requirementsQuery = useGetCheckoutRequirements(
        eventId, orderShortId,
        order?.status === 'RESERVED' && !order.is_expired
            && (order.payment_status !== 'AWAITING_PAYMENT' || editingFerries),
    );
    const requirements = requirementsQuery.data;

    const isEmailValid = (email: string) => {
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        return emailRegex.test(email);
    };

    const EmailCheckIcon = () => (
        <IconCircleCheck size={18} style={{color: 'var(--primary-color, #10B981)'}}/>
    );

    let productIndex = 0;

    const form = useForm({
        initialValues: {
            order: {
                first_name: "",
                last_name: "",
                email: "",
                email_confirmation: "",
                address: {},
                questions: {},
                opted_into_marketing: false,
            },
            products: [{
                first_name: "",
                last_name: "",
                email: "",
                email_confirmation: "",
                product_price_id: "",
                product_id: "",
                questions: {},
            }],
        },
        validate: {
            order: {
                email_confirmation: (value, values) =>
                    value !== values.order.email ? t`Email addresses do not match` : null,
            },
            products: {
                email_confirmation: (value, values, path) => {
                    const index = parseInt(path.split('.')[1]);
                    const product = values.products[index];
                    if (getTicketAttendeeIndices().length > 1 && (!individualDetails || !individualEmails)) return null;
                    if (product && product.email !== value) {
                        return t`Email addresses do not match`;
                    }
                    return null;
                },
            },
        },
        validateInputOnBlur: true,
    });

    const getTicketAttendeeIndices = (): number[] => {
        if (!products || !form.values.products) return [];

        const attendeeProductIds = new Set<IdParam>(
            products
                .filter(product => isGuestProduct(product))
                .map(product => product!.id)
        );

        return form.values.products
            .map((product, index) => attendeeProductIds.has(product.product_id) ? index : -1)
            .filter(index => index !== -1);
    };

    const getFirstTicketAttendeeIndex = (): number => {
        const indices = getTicketAttendeeIndices();
        return indices.length > 0 ? indices[0] : -1;
    };

    const totalTicketAttendees = getTicketAttendeeIndices().length;
    const ticketIndices = getTicketAttendeeIndices();

    const getGuestName = (index: number): { first_name: string, last_name: string } => {
        const guestNumber = ticketIndices.indexOf(index) + 1;
        const attendee = form.values.products?.[index];
        const buyerFirstName = form.values.order.first_name.trim();
        const buyerLastName = form.values.order.last_name.trim();

        if (individualDetails && (attendee?.first_name.trim() || attendee?.last_name.trim())) {
            return {
                first_name: attendee.first_name.trim() || form.values.order.first_name,
                last_name: attendee.last_name.trim() || form.values.order.last_name,
            };
        }
        if (guestNumber === 1 && (buyerFirstName || buyerLastName)) {
            return {first_name: form.values.order.first_name, last_name: form.values.order.last_name};
        }
        if (!buyerFirstName && !buyerLastName) {
            return {first_name: t`Guest`, last_name: String(guestNumber)};
        }

        return {first_name: buyerFirstName, last_name: `${buyerLastName} – ${t`Guest ${guestNumber}`}`.trim()};
    };
    const applicableRules = requirements?.community_rules.settings.is_enabled
        ? requirements.community_rules.rules.filter(rule => !rule.is_group_only || totalTicketAttendees >= 2)
        : [];
    const perRuleMode = requirements?.community_rules.settings.phrase_mode === 'PER_RULE';
    const phraseMatches = (actual: string, expected: string) => actual.trim().toLowerCase() === expected.trim().toLowerCase();
    const singlePhraseValid = () => confirmationPhrase.trim().toLocaleLowerCase()
        === requirements?.community_rules.settings.confirmation_phrase.trim().toLocaleLowerCase();
    const ruleHasQuiz = (rule: typeof applicableRules[number]) => !!rule.quiz_question && !!rule.quiz_options?.length && rule.quiz_correct_answer != null;
    const ruleRequiresPhrase = (rule: typeof applicableRules[number]) => perRuleMode
        && !ruleHasQuiz(rule) && !rule.is_group_only && !!rule.confirmation_phrase?.trim();
    const rulePhraseValid = (rule: typeof applicableRules[number]) => rule.is_group_only
        || !rule.confirmation_phrase?.trim()
        || phraseMatches(ruleConfirmationPhrases[rule.id] ?? '', rule.confirmation_phrase);
    const ruleAgreed = (rule: typeof applicableRules[number]) => ruleHasQuiz(rule)
        ? quizAnswers[rule.id] === rule.quiz_correct_answer
        : ruleRequiresPhrase(rule) ? rulePhraseValid(rule) : agreedRuleIds.includes(rule.id);
    const rulesKey = JSON.stringify([requirements?.community_rules.settings, applicableRules]);
    useEffect(() => {
        setRuleStep(-1);
        setAgreedRuleIds([]);
        setConfirmationPhrase('');
        setRuleConfirmationPhrases({});
        setQuizAnswers({});
        setWillShareRules(false);
    }, [rulesKey, eventId, orderShortId]);
    const ferryValid = !!requirements && ferrySelectionsValid(requirements, ticketIndices, ferrySelections, ferryBackupSelections);
    const missingFerryBackupChoices = requirements
        ? missingPendingBackupChoices(requirements, ticketIndices, ferrySelections, ferryBackupSelections)
        : [];
    const hasFerries = !!requirements && ticketIndices.length > 0
        && (requirements.sailings.OUTBOUND.length > 0 || requirements.sailings.RETURN.length > 0);
    const selectedFerryTotal = ticketIndices.reduce((total, index) => {
        return total + (['OUTBOUND', 'RETURN'] as const).reduce((sum, direction) => {
            const sailing = requirements?.sailings[direction].find(item => item.id === ferrySelections[index]?.[direction]);
            const pricedSailing = sailing?.is_provisional
                ? (ferryBackupSelections[index]?.[direction] === 'REFUND'
                    ? sailing
                    : requirements?.sailings[direction].find(item => item.id === ferryBackupSelections[index]?.[direction]))
                : sailing;
            return sum + Math.round((pricedSailing?.price ?? 0) * 100);
        }, 0);
    }, 0) / 100;
    const ferryDelta = selectedFerryTotal - (order?.ferry_total ?? 0);
    const previewOrder = order && {
        ...order,
        ferry_total: selectedFerryTotal,
        total_before_additions: order.total_before_additions + ferryDelta,
        total_gross: order.total_gross + ferryDelta,
        is_payment_required: order.total_gross + ferryDelta > 0,
    };
    const refundPolicy = event?.refund_policy;
    const refundPolicyAcknowledged = !!refundPolicy?.trim() && acknowledgedPolicy === refundPolicy;
    const refundPolicyRequired = !!refundPolicy?.trim() && !!event?.require_refund_policy_acknowledgement;

    const areOrderDetailsComplete = () => {
        const {first_name, last_name, email} = form.values.order;
        return first_name.trim() !== '' && last_name.trim() !== '' && isEmailValid(email);
    };

    const copyDetailsToAttendees = (option: 'none' | 'first' | 'all') => {
        if (!products) return;

        const ticketIndices = getTicketAttendeeIndices();
        if (ticketIndices.length === 0) return;

        const updatedProducts = form.values.products.map((product, index) => {
            const isTicketAttendee = ticketIndices.includes(index);
            const isFirst = index === ticketIndices[0];
            const shouldCopy = option === 'all' ? isTicketAttendee : (option === 'first' && isFirst);

            if (isTicketAttendee) {
                if (shouldCopy) {
                    return {
                        ...product,
                        first_name: form.values.order.first_name,
                        last_name: form.values.order.last_name,
                        email: form.values.order.email,
                        email_confirmation: form.values.order.email,
                    };
                } else {
                    return {
                        ...product,
                        first_name: "",
                        last_name: "",
                        email: "",
                        email_confirmation: "",
                    };
                }
            }
            return product;
        });

        form.setValues({
            ...form.values,
            products: updatedProducts,
        });
    };

    const handleCopyOptionChange = (value: string) => {
        const option = value as 'none' | 'first' | 'all';

        if (option !== 'none' && !areOrderDetailsComplete()) {
            return;
        }

        setCopyOption(option);
        copyDetailsToAttendees(option);
    };

    useEffect(() => {
        if (copyOption !== 'none' && !areOrderDetailsComplete()) {
            setCopyOption('none');
            copyDetailsToAttendees('none');
        }
    }, [form.values.order.first_name, form.values.order.last_name, form.values.order.email]);

    const mutation = useMutation({
        mutationFn: (orderData: FinaliseOrderPayload) => orderClientPublic.finaliseOrder(Number(eventId), String(orderShortId), orderData),

        onSuccess: (data) => {
            queryClient.setQueriesData<Order>({queryKey: [GET_ORDER_PUBLIC_QUERY_KEY, eventId, orderShortId]}, current =>
                current ? {...current, ...data.data, event: data.data.event ?? current.event} : data.data
            );
            void queryClient.invalidateQueries({
                queryKey: [GET_ORDER_PUBLIC_QUERY_KEY, eventId, orderShortId],
                refetchType: 'none',
            });
            const nextPage = data.data.is_payment_required ? 'payment' : 'summary';
            if (nextPage === 'summary') {
                trackEvent(AnalyticsEvents.PURCHASE_COMPLETED_FREE);
            }
            navigate(eventCheckoutPath(eventId, data.data.short_id, nextPage));
        },

        onError: (error: any) => {
            if (error?.response?.data?.errors && Object.keys(error?.response?.data?.errors).length > 0) {
                form.setErrors(error.response.data.errors);
                setCheckoutErrors(Object.values(error.response.data.errors).flatMap(value =>
                    Array.isArray(value) ? value.map(String) : [String(value)]
                ));
            } else if (error?.response?.data?.message) {
                notifications.show({
                    message: error?.response?.data?.message,
                });

                if (error.response.status === 409 && getEmbedMode() !== 'modal') {
                    navigate(eventHomepagePath(event as Event));
                }
            }
            if (error?.response?.status === 422) {
                if (!error.response.data?.errors) {
                    setCheckoutErrors([error.response.data?.message || t`Something went wrong`]);
                }
                requirementsQuery.refetch();
                setRuleStep(-1);
            }
        }
    });

    const createProductIdToQuestionMap = () => {
        const productIdToQuestionMap = new Map();

        productQuestions?.forEach(question => {
            question.product_ids?.forEach(id => {
                const existingQuestions = productIdToQuestionMap.get(id);
                productIdToQuestionMap.set(
                    id,
                    existingQuestions ? [...existingQuestions, question] : [question]
                );
            });
        });

        return productIdToQuestionMap;
    }

    const seatsForItem = (orderItemId?: number) =>
        (order?.seats ?? []).filter(seat => seat.order_item_id === orderItemId);

    const createProductsAndQuestions = (productIdToQuestionMap: Map<number, Question[]>) => {
        const products: any = [];

        orderItems?.forEach(orderItem => {
            Array.from(Array(orderItem?.quantity)).map((_, ticketIndex) => {
                products.push({
                    product_price_id: orderItem?.product_price_id,
                    product_id: orderItem?.product_id,
                    seat_uid: seatsForItem(orderItem?.id)[ticketIndex]?.seat_uid,
                    first_name: "",
                    last_name: "",
                    email: "",
                    email_confirmation: "",
                    questions: productIdToQuestionMap.get(orderItem?.product_id)?.map((question: Question) => {
                        return {
                            question_id: question.id,
                            response: {},
                        }
                    })
                });
            });
        });

        return products;
    }

    const createFormOrderQuestions = () => {
        const formOrderQuestions: any = [];

        orderQuestions?.forEach(orderQuestion => {
            formOrderQuestions.push({
                question_id: orderQuestion.id,
                response: {},
            });
        });

        return formOrderQuestions;
    }

    const findIneligibleAnswer = (): IneligibleAnswer | undefined => {
        const questionsById = indexQuestions(questions ?? []);
        const orderAnswers = answersByQuestionId(form.values.order?.questions);
        const ineligibleOrderQuestion = findDisqualifyingQuestion(orderQuestions ?? [], questionsById, orderAnswers);

        if (ineligibleOrderQuestion) {
            return {question: ineligibleOrderQuestion, scope: 'order'};
        }

        const entries: { product_id?: number | string; questions?: unknown }[] = form.values.products ?? [];

        for (const [index, entry] of entries.entries()) {
            const question = findDisqualifyingQuestion(
                (productQuestions ?? []).filter(candidate => candidate.product_ids?.includes(Number(entry.product_id))),
                questionsById,
                orderAnswers,
                answersByQuestionId(entry.questions),
                Number(entry.product_id),
            );

            if (question) {
                return {question, scope: index};
            }
        }

        return undefined;
    };

    const handleSubmit = (values: any) => {
        if (!requirements || !ferryValid) return;
        if (applicableRules.length > 0) {
            if (ruleStep < 0) {
                setRuleStep(0);
                return;
            }
            if (ruleStep < applicableRules.length
                || applicableRules.some(rule => !ruleAgreed(rule))
                || (!perRuleMode && !singlePhraseValid())
                || !willShareRules) return;
        }
        if (!previewOrder?.is_payment_required && refundPolicyRequired && !refundPolicyAcknowledged) return;
        setCheckoutErrors([]);
        const buyerContact = {
            first_name: values.order.first_name,
            last_name: values.order.last_name,
            email: values.order.email,
            email_confirmation: values.order.email,
        };
        const nonGuestTicketProductIds = new Set<IdParam>(
            (products ?? [])
                .filter(product => product?.product_type === 'TICKET' && !isGuestProduct(product))
                .map(product => product!.id)
        );
        const answeredQuestions = (entries: any[] | undefined) =>
            entries?.filter(entry => entry.response && Object.keys(entry.response).length > 0) ?? [];
        const {questions: orderQuestionValues, ...orderValues} = values.order;
        const editOrderQuestions = answeredQuestions(orderQuestionValues);
        mutation.mutate({
            ...values,
            ...(!previewOrder?.is_payment_required ? {refund_policy_acknowledged: refundPolicyAcknowledged} : {}),
            ...(editingFerries ? {order: {
                ...orderValues,
                ...(editOrderQuestions.length > 0 ? {questions: editOrderQuestions} : {}),
            }} : {}),
            products: values.products.map((product: any, index: number) => {
                const {questions: productQuestions, ...productValues} = product;
                const editProductQuestions = answeredQuestions(productQuestions);
                const useGroupDefaults = ticketIndices.length > 1 && ticketIndices.includes(index);
                const guestName = hasFerries ? getGuestName(index) : {
                    first_name: (individualDetails && product.first_name.trim()) || values.order.first_name,
                    last_name: (individualDetails && product.last_name.trim()) || values.order.last_name,
                };
                const groupContact = useGroupDefaults ? {
                    ...guestName,
                    email: (individualDetails && individualEmails && product.email.trim()) || values.order.email,
                    email_confirmation: (individualDetails && individualEmails && product.email.trim()) ? product.email_confirmation : values.order.email,
                } : {};
                const contact = nonGuestTicketProductIds.has(product.product_id) ? buyerContact : groupContact;
                const requestedWaitlist = Object.fromEntries(
                    Object.entries(ferryWaitlistSelections[index] ?? {}).filter(([direction, selection]) =>
                        requirements.sailings[direction as 'OUTBOUND' | 'RETURN']
                            .find(sailing => sailing.id === selection?.sailing_id)?.remaining_seats === 0,
                    ),
                );
                const fallback = ferryBackupSelections[index] ?? {};
                const backupSailings = Object.fromEntries(Object.entries(fallback).filter(([, value]) => typeof value === 'number'));
                const refundChoices = Object.fromEntries(Object.entries(fallback)
                    .filter(([, value]) => value === 'REFUND').map(([direction]) => [direction, true]));
                return {
                    ...(editingFerries ? {
                        ...productValues,
                        ...(editProductQuestions.length > 0 ? {questions: editProductQuestions} : {}),
                    } : product),
                    ...contact,
                    ...(ticketIndices.includes(index) && hasFerries ? {ferry_sailings: ferrySelections[index]} : {}),
                    ...(ticketIndices.includes(index) && hasFerries ? {
                        ferry_backup_sailings: backupSailings,
                        ferry_refund_if_not_running: refundChoices,
                    } : {}),
                    ...(Object.keys(requestedWaitlist).length > 0 ? {ferry_waitlist: requestedWaitlist} : {}),
                };
            }),
            ...(ticketIndices.length > 1 && (individualDetails || hasFerries) ? {individual_attendee_details: true} : {}),
            ...(requirements.community_rules.settings.is_enabled ? {
                community_rules: {
                    agreed_rule_ids: [...new Set(agreedRuleIds)],
                    confirmation_phrase: perRuleMode ? '' : applicableRules.length ? confirmationPhrase : requirements.community_rules.settings.confirmation_phrase,
                    ...(perRuleMode ? {rule_confirmation_phrases: ruleConfirmationPhrases} : {}),
                    quiz_answers: quizAnswers,
                },
            } : {}),
        });
    };

    useEffect(() => {
        if (isEventFetched && isOrderFetched && !isOrderFetching && isQuestionsFetched && productQuestions && orderQuestions) {
            const builtProducts = createProductsAndQuestions(createProductIdToQuestionMap());
            const formOrderQuestions = createFormOrderQuestions();

            const orderPrefill = {
                ...(editingFerries && order?.first_name && {first_name: order.first_name}),
                ...(editingFerries && order?.last_name && {last_name: order.last_name}),
                ...(editingFerries && order?.email && {email: order.email, email_confirmation: order.email}),
                ...(prefill.first_name !== undefined && {first_name: prefill.first_name}),
                ...(prefill.last_name !== undefined && {last_name: prefill.last_name}),
                ...(prefill.email !== undefined && {email: prefill.email, email_confirmation: prefill.email}),
            };

            const ticketProductIds = new Set(
                (products ?? [])
                    .filter(product => product && product.product_type === 'TICKET')
                    .map(product => product!.id)
            );

            const existingAttendees = editingFerries ? [...(order?.attendees ?? [])]
                .sort((a, b) => Number(a.id) - Number(b.id)) : [];
            const existingSelections: FerrySelections = {};
            const prefilledProducts = builtProducts.map((product: any, index: number) => {
                if (!ticketProductIds.has(product.product_id)) return product;

                const attendeeIndex = existingAttendees.findIndex(attendee =>
                    String(attendee.product_price_id) === String(product.product_price_id)
                    && (!product.seat_uid || attendee.seat_uid === product.seat_uid)
                );
                const attendee = attendeeIndex < 0 ? undefined : existingAttendees.splice(attendeeIndex, 1)[0];
                if (attendee) {
                    existingSelections[index] = Object.fromEntries(
                        (attendee.ferry_bookings ?? [])
                            .filter(booking => booking.sailing_id != null)
                            .map(booking => [booking.direction, booking.sailing_id])
                    );
                    return {...product, first_name: attendee.first_name, last_name: attendee.last_name,
                        email: attendee.email ?? '', email_confirmation: attendee.email ?? ''};
                }
                return !isPerOrderCollection ? {...product, ...orderPrefill} : product;
            });
            if (editingFerries) {
                setFerrySelections(existingSelections);
                const hasIndividualEmails = (order?.attendees ?? []).some(attendee =>
                    attendee.email?.trim().toLowerCase() !== order?.email?.trim().toLowerCase()
                );
                setIndividualEmails(hasIndividualEmails);
                setIndividualDetails(hasIndividualEmails || (order?.attendees ?? []).some(attendee =>
                    attendee.first_name !== order?.first_name || attendee.last_name !== order?.last_name
                ));
            }

            form.setValues({
                ...form.values,
                products: prefilledProducts,
                order: {
                    ...form.values.order,
                    ...orderPrefill,
                    ...(editingFerries && order?.address && {address: order.address}),
                    questions: formOrderQuestions,
                },
            });
        }
    }, [isEventFetched, isOrderFetched, isOrderFetching, isQuestionsFetched]);

    useEffect(() => {
        if (order?.status === 'RESERVED' && order.payment_link_created_at && !order.is_expired
            && (!editingFerries || order.is_payment_link_payer)) {
            navigate(eventCheckoutPath(eventId, order.short_id, 'payment'), {replace: true});
        }
    }, [order?.status, order?.payment_link_created_at, order?.is_payment_link_payer, editingFerries]);

    useEffect(() => {
        if ((order && event) && order?.is_expired && getEmbedMode() !== 'modal') {
            showInfo(t`This order has expired. Please start again.`);
            navigate(`/event/${eventId}/${event.slug}`);
        }
    }, [order, event]);

    if (!isEventFetched || !isOrderFetched) {
        return <LoadingSkeleton/>
    }

    if (order?.status === 'ABANDONED') {
        return <HomepageInfoMessage
            status="cancelled"
            message={t`Order was cancelled`}
            subtitle={t`This order was abandoned. You can start a new order anytime.`}
            link={eventHomepagePath(event as Event)}
            linkText={t`Back to Event`}
        />;
    }

    if (order?.payment_status === 'AWAITING_PAYMENT' && !editingFerries) {
        return <HomepageInfoMessage
            status="awaiting_payment"
            message={t`Waiting for payment`}
            subtitle={t`Complete your payment to secure your tickets.`}
            link={eventCheckoutPath(eventId, orderShortId, 'payment')}
            linkText={t`Complete Payment`}
        />;
    }

    if (order?.status === 'COMPLETED') {
        return <HomepageInfoMessage
            status="success"
            message={t`Order complete`}
            subtitle={t`Your tickets have been confirmed.`}
            link={eventCheckoutPath(eventId, orderShortId, 'summary')}
            linkText={t`View Order Details`}
        />;
    }

    if (order?.status === 'CANCELLED') {
        return <HomepageInfoMessage
            status="cancelled"
            message={t`Order cancelled`}
            subtitle={t`This order was cancelled. You can start a new order anytime.`}
            link={eventHomepagePath(event as Event)}
            linkText={t`Back to Event`}
        />;
    }

    if (isOrderError && orderError?.response?.status === 404) {
        if (isFromWaitlist && eventId) {
            clearWaitlistJoinedForEvent(eventId);
        }

        return (
            <HomepageInfoMessage
                status="not_found"
                message={isFromWaitlist ? t`Waitlist offer expired` : t`Order not found`}
                subtitle={isFromWaitlist
                    ? t`Your waitlist offer has expired and we were unable to complete your order. Please rejoin the waitlist to be notified when more spots become available.`
                    : t`We couldn't find this order. It may have been removed.`}
                link={eventHomepagePath(event as Event)}
                linkText={t`Go to Event Page`}
            />
        );
    }

    if (isOrderError || isEventError || isQuestionsError) {
        return (
            <HomepageInfoMessage
                status="error"
                message={t`Something went wrong`}
                subtitle={t`We hit a snag loading this page. Please try again.`}
                link={eventHomepagePath(event as Event)}
                linkText={t`Back to Event`}
            />
        );
    }

    if (requirementsQuery.isLoading) return <LoadingSkeleton/>;
    if (requirementsQuery.isError || !requirements) {
        return <HomepageInfoMessage
            status="error"
            message={t`Something went wrong`}
            subtitle={t`We hit a snag loading this page. Please try again.`}
            link={eventHomepagePath(event as Event)}
            linkText={t`Back to Event`}
        />;
    }

    const orderRequiresAttendeeDetails = orderItems?.some(orderItem => {
        const product = products?.find(product => product!.id === orderItem.product_id);
        return isGuestProduct(product);
    });

    const ineligibleAnswer = findIneligibleAnswer();
    const isAttendeeLocked = (attendeeIndex: number) => ineligibleAnswer !== undefined
        && (ineligibleAnswer.scope === 'order' || attendeeIndex > ineligibleAnswer.scope);

    return (
        <form onSubmit={form.onSubmit(handleSubmit)}>

            <CheckoutContent>
                <CheckoutStepTitle
                    title={t`Details`}
                    subtitle={previewOrder?.is_payment_required
                        ? t`Next: payment`
                        : t`Next: review your order`}
                />

                {isFromWaitlist && (
                    <div className={classes.waitlistBanner}>
                        <div className={classes.waitlistBannerIcon}>
                            <IconClock size={22}/>
                        </div>
                        <div>
                            <p className={classes.waitlistBannerTitle}>
                                {t`You've been offered a spot!`}
                            </p>
                            <p className={classes.waitlistBannerText}>
                                {t`Complete your order to secure your tickets. This offer is time-limited, so don't wait too long.`}
                            </p>
                        </div>
                    </div>
                )}

                {(event && previewOrder) && (
                    <InlineOrderSummary event={event} order={previewOrder} defaultExpanded={true}/>
                )}

                <h2 className={classes.sectionHeading}>
                    {t`Your Details`}
                </h2>
                <p className={classes.sectionHelper}>
                    {t`We'll send your tickets to this email`}
                </p>

                <Card>
                    <InputGroup>
                        <TextInput
                            withAsterisk
                            label={t`First Name`}
                            placeholder={totalTicketAttendees > 1 ? form.values.order.first_name || t`First name` : t`First name`}
                            disabled={isLocked('first_name')}
                            {...form.getInputProps("order.first_name")}
                        />
                        <TextInput
                            withAsterisk
                            label={t`Last Name`}
                            placeholder={totalTicketAttendees > 1 ? form.values.order.last_name || t`Last Name` : t`Last Name`}
                            disabled={isLocked('last_name')}
                            {...form.getInputProps("order.last_name")}
                        />
                    </InputGroup>

                    <InputGroup>
                        <TextInput
                            withAsterisk
                            type={"email"}
                            label={t`Email Address`}
                            placeholder={totalTicketAttendees > 1 ? form.values.order.email || t`Email Address` : t`Email Address`}
                            disabled={isLocked('email')}
                            rightSection={isEmailValid(form.values.order.email) ? <EmailCheckIcon/> : null}
                            {...form.getInputProps("order.email")}
                        />
                        <TextInput
                            withAsterisk
                            type={"email"}
                            label={t`Confirm Email Address`}
                            placeholder={totalTicketAttendees > 1 ? form.values.order.email || t`Confirm Email Address` : t`Confirm Email Address`}
                            disabled={isLocked('email')}
                            rightSection={isEmailValid(form.values.order.email_confirmation) ? <EmailCheckIcon/> : null}
                            {...form.getInputProps("order.email_confirmation")}
                        />
                    </InputGroup>

                    {orderRequiresAttendeeDetails && totalTicketAttendees > 1 && (
                        <div className={classes.copyDetailsSection}>
                            <Switch
                                label={t`Add names for each guest`}
                                description={t`Helpful if your group is taking different ferries.`}
                                checked={individualDetails}
                                onChange={event => {
                                    const checked = event.currentTarget.checked;
                                    setIndividualDetails(checked);
                                    if (checked && ticketIndices[0] !== undefined) {
                                        const firstGuestIndex = ticketIndices[0];
                                        if (!form.values.products[firstGuestIndex]?.first_name.trim()) {
                                            form.setFieldValue(`products.${firstGuestIndex}.first_name`, form.values.order.first_name);
                                        }
                                        if (!form.values.products[firstGuestIndex]?.last_name.trim()) {
                                            form.setFieldValue(`products.${firstGuestIndex}.last_name`, form.values.order.last_name);
                                        }
                                    }
                                    if (!checked) setIndividualEmails(false);
                                    form.clearErrors();
                                }}
                            />
                            {individualDetails && <Checkbox
                                label={t`Send tickets to each guest's own email`}
                                description={t`Leave unchecked to send all tickets to your email above.`}
                                checked={individualEmails}
                                onChange={event => {
                                    const checked = event.currentTarget.checked;
                                    setIndividualEmails(checked);
                                    if (checked && ticketIndices[0] !== undefined) {
                                        const firstGuestIndex = ticketIndices[0];
                                        const firstGuest = form.values.products[firstGuestIndex];
                                        if (!firstGuest?.email.trim()) {
                                            form.setFieldValue(`products.${firstGuestIndex}.email`, form.values.order.email);
                                        }
                                        if (!firstGuest?.email_confirmation.trim()) {
                                            form.setFieldValue(`products.${firstGuestIndex}.email_confirmation`, form.values.order.email);
                                        }
                                    }
                                    form.clearErrors();
                                }}
                            />}
                        </div>
                    )}
                    {orderRequiresAttendeeDetails && !isPerOrderCollection && totalTicketAttendees === 1 && !lock && (
                        <div className={classes.copyDetailsSection}>
                                <Tooltip
                                    label={t`Fill in your details above first`}
                                    disabled={areOrderDetailsComplete()}
                                    position="right"
                                    withArrow
                                >
                                    <div style={{display: 'inline-block'}}>
                                        <Checkbox
                                            size="sm"
                                            label={t`Copy details to first attendee`}
                                            checked={copyOption === 'first'}
                                            disabled={!areOrderDetailsComplete()}
                                            onChange={(e) => handleCopyOptionChange(e.currentTarget.checked ? 'first' : 'none')}
                                        />
                                    </div>
                                </Tooltip>
                        </div>
                    )}

                    {requireBillingAddress && (
                        <>
                            <h3 style={{marginBottom: 5}}>
                                {t`Billing Address`}
                            </h3>

                            <InputGroup>
                                <TextInput
                                    withAsterisk
                                    label={t`Address Line 1`}
                                    placeholder={t`Address Line 1`}
                                    {...form.getInputProps("order.address.address_line_1")}
                                />
                                <TextInput
                                    label={t`Address Line 2`}
                                    placeholder={t`Address Line 2`}
                                    {...form.getInputProps("order.address.address_line_2")}
                                />
                            </InputGroup>

                            <InputGroup>
                                <TextInput
                                    withAsterisk
                                    label={t`City`}
                                    placeholder={t`City`}
                                    {...form.getInputProps("order.address.city")}
                                />
                                <TextInput
                                    withAsterisk
                                    label={t`State or Region`}
                                    placeholder={t`State or Region`}
                                    {...form.getInputProps("order.address.state_or_region")}
                                />
                            </InputGroup>

                            <InputGroup>
                                <TextInput
                                    label={t`ZIP / Postal Code`}
                                    placeholder={t`ZIP or Postal Code`}
                                    {...form.getInputProps("order.address.zip_or_postal_code")}
                                />
                                <NativeSelect
                                    withAsterisk
                                    label={t`Country`}
                                    data={countries}
                                    {...form.getInputProps("order.address.country")}
                                />
                            </InputGroup>
                        </>
                    )}

                    {orderQuestions && <CheckoutOrderQuestions form={form} questions={orderQuestions} allQuestions={questions}/>}

                    {event?.settings?.show_marketing_opt_in && (
                        <LockedFields locked={ineligibleAnswer?.scope === 'order'}>
                            <Checkbox
                                mt="md"
                                label={t`Keep me updated on news and events from ${event?.organizer?.name || t`this organizer`}`}
                                {...form.getInputProps('order.opted_into_marketing', {type: 'checkbox'})}
                            />
                        </LockedFields>
                    )}
                </Card>

                {orderItems?.map(orderItem => {
                    const product = products?.find(product => product!.id === orderItem.product_id);
                    const productRequiresDetails = isGuestProduct(product)
                        && (totalTicketAttendees > 1 ? individualDetails : !isPerOrderCollection);
                    const productHasQuestions = productQuestions?.some(question => question.product_ids?.includes(orderItem.product_id));

                    if (!product) {
                        return null;
                    }

                    if (!productRequiresDetails && !productHasQuestions) {
                        productIndex += orderItem.quantity ?? 0;
                        return null;
                    }

                    return (
                        <div key={orderItem.product_id + orderItem.id} className={classes.ticketSection}>
                            <div className={classes.ticketTypeHeader}>
                                <h3>{orderItem?.item_name}</h3>
                                <span className={classes.ticketCountBadge}>
                                    {orderItem.quantity === 1
                                        ? t`1 ticket`
                                        : t`${orderItem.quantity} tickets`}
                                </span>
                            </div>
                            {Array.from(Array(orderItem?.quantity)).map((_, index) => {
                                const currentProductIndex = productIndex;
                                const ticketIndices = getTicketAttendeeIndices();
                                const isTicketAttendee = ticketIndices.includes(currentProductIndex);
                                const isFirstTicketAttendee = currentProductIndex === getFirstTicketAttendeeIndex();
                                const isCopied = isTicketAttendee && (
                                    copyOption === 'all' || (copyOption === 'first' && isFirstTicketAttendee)
                                );

                                const currentProduct = form.values.products[currentProductIndex];
                                const valuesMatchOrder = currentProduct &&
                                    currentProduct.first_name === form.values.order.first_name &&
                                    currentProduct.last_name === form.values.order.last_name &&
                                    currentProduct.email === form.values.order.email;

                                const showCopiedBadge = isCopied && productRequiresDetails && valuesMatchOrder;

                                const productInputs = (
                                    <LockedFields key={`${orderItem.id} ${index}`} locked={isAttendeeLocked(currentProductIndex)}>
                                        <Card className={classes.attendeeCard}>
                                            <div className={classes.attendeeCardHeader}>
                                                <div className={classes.attendeeHeaderLeft}>
                                                    <div className={classes.attendeeNumber}>
                                                        {index + 1}
                                                    </div>
                                                    <div className={classes.attendeeInfo}>
                                                        <h4>
                                                            {isGuestProduct(product) ? t`Attendee` : t`Item`} {index + 1}
                                                        </h4>
                                                        <span className={classes.attendeeTicketType}>
                                                            {[orderItem?.item_name, seatsForItem(orderItem?.id)[index]?.seat_label]
                                                                .filter(Boolean).join(' · ')}
                                                        </span>
                                                    </div>
                                                </div>
                                                {showCopiedBadge && (
                                                    <span className={classes.copiedBadge}>
                                                        {t`Copied from above`}
                                                    </span>
                                                )}
                                            </div>

                                            {productRequiresDetails && (
                                                <>
                                                    <InputGroup>
                                                        <TextInput
                                                            withAsterisk={totalTicketAttendees === 1}
                                                            label={t`First Name`}
                                                            placeholder={t`First name`}
                                                            disabled={isLocked('first_name')}
                                                            {...form.getInputProps(`products.${currentProductIndex}.first_name`)}
                                                        />
                                                        <TextInput
                                                            withAsterisk={totalTicketAttendees === 1}
                                                            label={t`Last Name`}
                                                            placeholder={t`Last Name`}
                                                            disabled={isLocked('last_name')}
                                                            {...form.getInputProps(`products.${currentProductIndex}.last_name`)}
                                                        />
                                                    </InputGroup>

                                                    {(totalTicketAttendees === 1 || individualEmails) && <InputGroup>
                                                        <TextInput
                                                            withAsterisk={totalTicketAttendees === 1}
                                                            type={"email"}
                                                            label={t`Email Address`}
                                                            placeholder={t`Email Address`}
                                                            disabled={isLocked('email')}
                                                            rightSection={isEmailValid(form.values.products[currentProductIndex]?.email || '') ?
                                                                <EmailCheckIcon/> : null}
                                                            {...form.getInputProps(`products.${currentProductIndex}.email`)}
                                                        />
                                                        <TextInput
                                                            withAsterisk={totalTicketAttendees === 1}
                                                            type={"email"}
                                                            label={t`Confirm Email Address`}
                                                            placeholder={t`Confirm Email Address`}
                                                            disabled={isLocked('email')}
                                                            rightSection={isEmailValid(form.values.products[currentProductIndex]?.email_confirmation || '') ?
                                                                <EmailCheckIcon/> : null}
                                                            {...form.getInputProps(`products.${currentProductIndex}.email_confirmation`)}
                                                        />
                                                    </InputGroup>}
                                                </>
                                            )}

                                            {productQuestions &&
                                                <CheckoutProductQuestions
                                                    index={currentProductIndex}
                                                    product={product}
                                                    form={form}
                                                    questions={productQuestions}
                                                    allQuestions={questions}/>}
                                        </Card>
                                    </LockedFields>
                                );

                                productIndex++;

                                return productInputs;
                            })}
                        </div>
                    );
                })}

                {!!event?.settings?.pre_checkout_message && (
                    <Card>
                        <UserGeneratedContent html={event?.settings?.pre_checkout_message}/>
                    </Card>
                )}

                {hasFerries && <CheckoutFerries
                    requirements={requirements}
                    indices={ticketIndices}
                    names={form.values.order.first_name.trim() || form.values.order.last_name.trim()
                        ? Object.fromEntries(ticketIndices.map(index => {
                            const {first_name, last_name} = getGuestName(index);
                            return [index, `${first_name} ${last_name}`.trim()];
                        }))
                        : {}}
                    selections={ferrySelections}
                    backups={ferryBackupSelections}
                    waitlistSelections={ferryWaitlistSelections}
                    timezone={event?.timezone || 'UTC'}
                    currency={event?.currency || 'USD'}
                    onChange={selections => {
                        setFerrySelections(selections);
                        setRuleStep(-1);
                        setCheckoutErrors([]);
                    }}
                    onBackupChange={setFerryBackupSelections}
                    onWaitlistChange={setFerryWaitlistSelections}
                />}

                {checkoutErrors.length > 0 && <Card>
                    <div role="alert">{checkoutErrors.map((message, index) => <Text c="red" key={index}>{message}</Text>)}</div>
                </Card>}

                {ruleStep >= 0 && applicableRules.length > 0 && <Card>
                    {ruleStep < applicableRules.length ? <>
                        <Text size="sm">{t`${ruleStep + 1} of ${applicableRules.length}`}</Text>
                        <Text fw={700} size="lg">{applicableRules[ruleStep].title}</Text>
                        <Text style={{whiteSpace: 'pre-wrap'}}>{applicableRules[ruleStep].body}</Text>
                        {!ruleHasQuiz(applicableRules[ruleStep]) && !ruleRequiresPhrase(applicableRules[ruleStep]) && <Checkbox
                            mt="md"
                            label={t`I agree`}
                            checked={agreedRuleIds.includes(applicableRules[ruleStep].id)}
                            onChange={event => {
                                const id = applicableRules[ruleStep].id;
                                setAgreedRuleIds(event.currentTarget.checked
                                    ? [...new Set([...agreedRuleIds, id])]
                                    : agreedRuleIds.filter(ruleId => ruleId !== id));
                            }}
                        />}
                        {ruleRequiresPhrase(applicableRules[ruleStep]) && <TextInput
                            mt="md"
                            label={t`Type the confirmation phrase: ${applicableRules[ruleStep].confirmation_phrase}`}
                            value={ruleConfirmationPhrases[applicableRules[ruleStep].id] ?? ''}
                            onChange={event => setRuleConfirmationPhrases({...ruleConfirmationPhrases, [applicableRules[ruleStep].id]: event.currentTarget.value})}
                        />}
                        {ruleHasQuiz(applicableRules[ruleStep]) && <Radio.Group
                            mt="md"
                            label={applicableRules[ruleStep].quiz_question}
                            value={quizAnswers[applicableRules[ruleStep].id] === undefined ? "" : String(quizAnswers[applicableRules[ruleStep].id])}
                            onChange={value => setQuizAnswers({...quizAnswers, [applicableRules[ruleStep].id]: Number(value)})}
                        >
                            <Stack gap="xs" mt="xs">
                                {applicableRules[ruleStep].quiz_options?.map((option, index) =>
                                    <Radio key={index} value={String(index)} label={option}/>)}
                            </Stack>
                            {quizAnswers[applicableRules[ruleStep].id] !== undefined && <Text mt="xs" size="sm"
                                c={ruleAgreed(applicableRules[ruleStep]) ? "green" : "red"} role="status">
                                {ruleAgreed(applicableRules[ruleStep]) ? t`Correct answer` : t`Not quite. Please try again.`}
                            </Text>}
                        </Radio.Group>}
                        <Button type="button" mt="md" disabled={!ruleAgreed(applicableRules[ruleStep])}
                                onClick={() => setRuleStep(ruleStep + 1)}>{t`Next`}</Button>
                    </> : <>
                        <Text>{t`You agree for yourself, and you are responsible for sharing these rules with everyone in your group.`}</Text>
                        <Checkbox
                            mt="md"
                            label={t`I will`}
                            checked={willShareRules}
                            onChange={event => setWillShareRules(event.currentTarget.checked)}
                        />
                        {!perRuleMode && <TextInput
                            mt="md"
                            label={t`Type the confirmation phrase: ${requirements.community_rules.settings.confirmation_phrase}`}
                            value={confirmationPhrase}
                            onChange={event => setConfirmationPhrase(event.currentTarget.value)}
                        />}
                    </>}
                </Card>}

                {!previewOrder?.is_payment_required && (applicableRules.length === 0 || ruleStep >= applicableRules.length) && (
                    <RefundPolicy
                        policy={refundPolicy}
                        required={refundPolicyRequired}
                        acknowledged={refundPolicyAcknowledged}
                        onChange={acknowledged => setAcknowledgedPolicy(acknowledged ? refundPolicy ?? null : null)}
                    />
                )}

                <div className={classes.checkoutActions}>
                    {missingFerryBackupChoices.length > 0 && (
                        <Text c="red" size="sm" role="alert">
                            {t`Select a backup sailing or refund option for each pending ferry above to continue.`}
                        </Text>
                    )}
                    <Button
                        className={classes.continueButton}
                        loading={mutation.isPending}
                        disabled={!!ineligibleAnswer || !ferryValid || (ruleStep >= 0 && ruleStep < applicableRules.length)
                            || (ruleStep >= applicableRules.length && applicableRules.length > 0
                                && (!willShareRules || applicableRules.some(rule => !ruleAgreed(rule))
                                    || (!perRuleMode && !singlePhraseValid())))
                            || (!previewOrder?.is_payment_required && refundPolicyRequired && !refundPolicyAcknowledged
                                && (applicableRules.length === 0 || ruleStep >= applicableRules.length))}
                        type="submit"
                        rightSection={previewOrder?.is_payment_required ? <IconArrowRight size={18}/> : undefined}
                        leftSection={!previewOrder?.is_payment_required ? <IconCheck size={18}/> : undefined}
                    >
                        {applicableRules.length > 0 && ruleStep < 0 ? t`Continue to community rules`
                            : previewOrder?.is_payment_required ? t`Continue to Payment` : t`Complete Order`}
                    </Button>
                    {ineligibleAnswer && (
                        <div className={classes.ineligibleHint} data-testid="checkout-ineligible-hint">
                            <IconCircleX size={18} className={classes.ineligibleHintIcon} aria-hidden/>
                            <p className={classes.ineligibleHintText}>
                                {ineligibleAnswer.question.disqualification_message
                                    || t`This answer means you can't register for this event.`}
                                {getEmbedMode() !== 'modal' && (
                                    <button
                                        type="button"
                                        className={classes.ineligibleHintAction}
                                        onClick={() => navigate(eventHomepagePath(event as Event))}
                                    >
                                        {t`Leave checkout`}
                                    </button>
                                )}
                            </p>
                        </div>
                    )}
                    {!!getConfig('VITE_TOS_URL') && (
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
        </form>
    );
}

export default CollectInformation;
