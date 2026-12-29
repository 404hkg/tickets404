import {t} from "@lingui/macro";
import {NavLink, useParams} from "react-router";
import {Badge, Button, Group, Radio, Select, SimpleGrid, Stack, Text, TextInput} from "@mantine/core";
import {
    IconCalendar,
    IconCalendarEvent,
    IconExternalLink,
    IconMapPin,
    IconPrinter,
    IconTicket,
    IconAlertCircle,
    IconMail,
} from "@tabler/icons-react";
import {useForm} from "@mantine/form";
import {useState} from "react";
import {useMutation, useQuery} from "@tanstack/react-query";

import {useGetOrdersByLookupToken} from "../../../queries/useGetOrdersByLookupToken.ts";
import {useSendTicketLookupEmail} from "../../../mutations/useSendTicketLookupEmail.ts";
import {CheckoutSailing, FerryDirection, orderClientPublic} from "../../../api/order.client.ts";
import {dateToBrowserTz, prettyDate} from "../../../utilites/dates.ts";
import {resolveEventLocation} from "../../../utilites/effectiveLocation.ts";
import {formatAddress} from "../../../utilites/addressUtilities.ts";
import {showError, showSuccess} from "../../../utilites/notifications.tsx";

import {Card} from "../../common/Card";
import {LoadingMask} from "../../common/LoadingMask";
import {PoweredByFooter} from "../../common/PoweredByFooter";
import {EventDateRange} from "../../common/EventDateRange";
import {CheckoutContent} from "../../layouts/Checkout/CheckoutContent";

import {Event, LocationType, Order} from "../../../types.ts";
import classes from './MyTickets.module.scss';

const OrderStatusBadge = () => (
    <Badge variant="light" color="green" size="sm">
        {t`Completed`}
    </Badge>
);

const WaitlistOrderControls = ({order, event}: {order: Order; event: Event}) => {
    const [targets, setTargets] = useState<Partial<Record<FerryDirection, number | null>>>({});
    const [preferences, setPreferences] = useState<Partial<Record<FerryDirection, 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP'>>>({});
    const [joined, setJoined] = useState<Partial<Record<FerryDirection, {position: number; leaveUrl: string}>>>({});
    const sailings = useQuery({
        queryKey: ['public-ferry-waitlist-sailings', event.id],
        queryFn: () => orderClientPublic.ferryWaitlistSailings(Number(event.id)),
        enabled: Boolean(order.has_ferry_bookings && event.id),
    });
    const join = useMutation({
        mutationFn: ({sailingId, attendeeIds, preference}: {
            sailingId: number;
            attendeeIds: string[];
            preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP';
        }) => orderClientPublic.joinFerryWaitlist(Number(event.id), sailingId, attendeeIds, preference),
    });

    if (!order.has_ferry_bookings) return null;

    const directions: FerryDirection[] = ['OUTBOUND', 'RETURN'];
    const attendees = (order.attendees ?? []).filter(attendee => attendee.status === 'ACTIVE');
    const getOptions = (direction: FerryDirection): CheckoutSailing[] =>
        (sailings.data?.[direction] ?? []).filter(sailing => sailing.remaining_seats === 0);

    return <Stack gap="sm" mt="md">
        <Text fw={600}>{t`Full ferry sailings`}</Text>
        {directions.map(direction => {
            const directionAttendees = attendees.filter(attendee =>
                attendee.ferry_bookings?.some(booking => booking.direction === direction)
            );
            const options = getOptions(direction);
            if (!directionAttendees.length || !options.length) return null;
            const value = targets[direction] == null ? null : String(targets[direction]);
            const selected = options.find(sailing => sailing.id === targets[direction]);
            const selectedAttendees = selected
                ? directionAttendees.filter(attendee => attendee.ferry_bookings?.some(
                    booking => booking.direction === direction && booking.sailing_id !== selected.id,
                ))
                : [];
            const preference = preferences[direction] ?? 'ANY_SINGLE_SEAT';
            const joinedEntry = joined[direction];
            const labels = options.map(sailing => ({
                value: String(sailing.id),
                label: `${prettyDate(sailing.departs_at, event.timezone, true)} · ${sailing.departure_pier.name}`,
            }));

            return <Stack key={direction} gap="xs">
                <Select
                    label={direction === 'OUTBOUND' ? t`Getting there` : t`Getting back`}
                    placeholder={t`Select a full sailing`}
                    data={labels}
                    value={value}
                    onChange={next => setTargets(current => ({...current, [direction]: next ? Number(next) : null}))}
                />
                {directionAttendees.length > 1 && <Radio.Group
                    value={preference}
                    onChange={next => setPreferences(current => ({
                        ...current,
                        [direction]: next as 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP',
                    }))}
                >
                    <Stack gap={4}>
                        <Radio value="ANY_SINGLE_SEAT" label={t`Notify me if any single seat becomes available`}/>
                        <Radio value="WHOLE_GROUP" label={t`Only notify me when enough seats are available for the whole group`}/>
                    </Stack>
                </Radio.Group>}
                {joinedEntry
                    ? <Group>
                        <Text size="sm">{t`You're #${joinedEntry.position} on this waitlist.`}</Text>
                        <Button component="a" href={joinedEntry.leaveUrl} target="_blank" rel="noreferrer" variant="default">
                            {t`Leave waitlist`}
                        </Button>
                    </Group>
                    : <Button
                        disabled={!selected || !selectedAttendees.length}
                        loading={join.isPending}
                        onClick={() => {
                            if (!selected) return;
                            join.mutate({
                                sailingId: selected.id,
                                attendeeIds: selectedAttendees.map(attendee => attendee.short_id),
                                preference,
                            }, {
                                onSuccess: result => {
                                    setJoined(current => ({
                                        ...current,
                                        [direction]: {position: result.position, leaveUrl: result.leave_url},
                                    }));
                                    showSuccess(t`Joined the ferry waitlist`);
                                },
                                onError: () => showError(t`Could not join this ferry waitlist. Please try again.`),
                            });
                        }}
                    >{t`Join waitlist`}</Button>}
            </Stack>;
        })}
    </Stack>;
};

const OrderCard = ({order}: { order: Order }) => {
    const event = order.event as Event;
    const occurrenceId = order.attendees?.[0]?.event_occurrence_id
        ?? order.order_items?.[0]?.event_occurrence_id;
    const occurrence = occurrenceId != null
        ? event?.occurrences?.find((o) => o.id === occurrenceId) ?? null
        : null;
    const effective = resolveEventLocation(event, occurrence);
    const venueName = effective?.type === LocationType.InPerson
        ? (effective.location?.name || effective.location?.structured_address?.venue_name || null)
        : null;
    const formattedAddress = effective?.type === LocationType.InPerson && effective.location?.structured_address
        ? formatAddress(effective.location.structured_address)
        : '';
    const locationLabel = effective?.type === LocationType.InPerson
        ? [venueName, formattedAddress].filter(Boolean).join(', ') || null
        : effective?.type === LocationType.Online
            ? t`Online`
            : null;
    const ticketCount = order.attendees?.length || 0;
    const orderUrl = `/checkout/${event?.id}/${order.short_id}/summary`;
    const printUrl = `/order/${event?.id}/${order.short_id}/print`;

    return (
        <Card className={classes.orderCard}>
            <div className={classes.orderHeader}>
                <div className={classes.eventInfo}>
                    <h3 className={classes.eventTitle}>{event?.title}</h3>
                    <OrderStatusBadge/>
                </div>
                <Text size="xs" c="dimmed">
                    {t`Order`} #{order.public_id}
                </Text>
            </div>

            <SimpleGrid cols={{base: 1, sm: 2}} spacing="md" className={classes.orderDetails}>
                <div className={classes.detailItem}>
                    <Group gap="xs" wrap="nowrap">
                        <IconCalendarEvent size={18} style={{color: 'var(--mantine-color-gray-6)'}}/>
                        <div>
                            <Text size="xs" c="dimmed">{t`Event Date`}</Text>
                            <Text size="sm"><EventDateRange event={event} occurrence={occurrence ?? undefined}/></Text>
                        </div>
                    </Group>
                </div>

                {locationLabel && (
                    <div className={classes.detailItem}>
                        <Group gap="xs" wrap="nowrap">
                            <IconMapPin size={18} style={{color: 'var(--mantine-color-gray-6)'}}/>
                            <div>
                                <Text size="xs" c="dimmed">{t`Location`}</Text>
                                <Text size="sm" lineClamp={1}>{locationLabel}</Text>
                            </div>
                        </Group>
                    </div>
                )}

                <div className={classes.detailItem}>
                    <Group gap="xs" wrap="nowrap">
                        <IconTicket size={18} style={{color: 'var(--mantine-color-gray-6)'}}/>
                        <div>
                            <Text size="xs" c="dimmed">{t`Tickets`}</Text>
                            <Text size="sm">{ticketCount} {ticketCount === 1 ? t`ticket` : t`tickets`}</Text>
                        </div>
                    </Group>
                </div>

                <div className={classes.detailItem}>
                    <Group gap="xs" wrap="nowrap">
                        <IconCalendar size={18} style={{color: 'var(--mantine-color-gray-6)'}}/>
                        <div>
                            <Text size="xs" c="dimmed">{t`Purchased`}</Text>
                            <Text size="sm">{event && dateToBrowserTz(order.created_at, event.timezone)}</Text>
                        </div>
                    </Group>
                </div>
            </SimpleGrid>

            <Group gap="sm" mt="md" wrap="wrap">
                <Button
                    component={NavLink}
                    to={orderUrl}
                    variant="gradient"
                    gradient={{ from: 'grape', to: 'pink', deg: 90 }}
                    size="sm"
                    leftSection={<IconExternalLink size={16}/>}
                >
                    {t`View Order`}
                </Button>
                {ticketCount > 0 && (
                    <Button
                        variant="subtle"
                        size="sm"
                        leftSection={<IconPrinter size={16}/>}
                        onClick={() => window?.open(printUrl, '_blank')}
                    >
                        {t`Print Tickets`}
                    </Button>
                )}
            </Group>
            {event && <WaitlistOrderControls order={order} event={event}/>}
        </Card>
    );
};

export const MyTickets = () => {
    const {token} = useParams();
    const {data: orders, isLoading, isError, error} = useGetOrdersByLookupToken(token);
    const [requestSuccess, setRequestSuccess] = useState(false);
    const ticketLookupMutation = useSendTicketLookupEmail();

    const form = useForm({
        initialValues: {
            email: '',
        }
    });

    const handleRequestNewLink = (values: { email: string }) => {
        ticketLookupMutation.mutate(values.email, {
            onSuccess: () => {
                setRequestSuccess(true);
            },
            onError: () => {
                showError(t`Something went wrong. Please try again.`);
            }
        });
    };

    if (isLoading) {
        return <LoadingMask/>;
    }

    if (isError) {
        return (
            <CheckoutContent>
                <div className={classes.container}>
                    <div className={classes.header}>
                        <IconAlertCircle size={48} className={classes.headerIconError}/>
                        <h1>{t`Link Expired or Invalid`}</h1>
                        <p className={classes.subtitle}>
                            {error?.message || t`This link is invalid or has expired.`}
                        </p>
                    </div>

                    <Card className={classes.requestCard}>
                        <div className={classes.requestHeader}>
                            <IconMail size={20}/>
                            <Text fw={500}>{t`Request a new link`}</Text>
                        </div>

                        {requestSuccess ? (
                            <div className={classes.successMessage}>
                                <p>{t`Check your inbox! If tickets are associated with this email, you'll receive a link to view them.`}</p>
                                <Button
                                    variant="subtle"
                                    size="sm"
                                    onClick={() => {
                                        setRequestSuccess(false);
                                        form.reset();
                                    }}
                                >
                                    {t`Try another email`}
                                </Button>
                            </div>
                        ) : (
                            <form onSubmit={form.onSubmit(handleRequestNewLink)}>
                                <div className={classes.requestForm}>
                                    <TextInput
                                        {...form.getInputProps('email')}
                                        type="email"
                                        placeholder={t`Enter your email`}
                                        required
                                        className={classes.emailInput}
                                    />
                                    <Button
                                        type="submit"
                                        color="secondary.5"
                                        loading={ticketLookupMutation.isPending}
                                        disabled={ticketLookupMutation.isPending}
                                    >
                                        {t`Send`}
                                    </Button>
                                </div>
                            </form>
                        )}
                    </Card>
                </div>
                <PoweredByFooter/>
            </CheckoutContent>
        );
    }

    if (!orders || orders.length === 0) {
        return (
            <CheckoutContent>
                <div className={classes.container}>
                    <div className={classes.header}>
                        <IconTicket size={48} className={classes.headerIcon}/>
                        <h1>{t`No Tickets Found`}</h1>
                        <p className={classes.subtitle}>
                            {t`We couldn't find any orders associated with this email address.`}
                        </p>
                    </div>
                </div>
                <PoweredByFooter/>
            </CheckoutContent>
        );
    }

    return (
        <CheckoutContent>
            <div className={classes.container}>
                <div className={classes.header}>
                    <IconTicket size={48} className={classes.headerIcon}/>
                    <h1>{t`My Tickets`}</h1>
                    <p className={classes.subtitle}>
                        {t`Here are all the tickets associated with your email address.`}
                    </p>
                </div>

                <div className={classes.ordersList}>
                    {orders.map((order) => (
                        <OrderCard key={order.short_id} order={order}/>
                    ))}
                </div>
            </div>
            <PoweredByFooter/>
        </CheckoutContent>
    );
};

export default MyTickets;
