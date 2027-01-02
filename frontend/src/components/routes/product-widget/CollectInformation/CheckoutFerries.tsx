import {ActionIcon, Badge, Card, Checkbox, Group, Radio, Select, Stack, Switch, Text} from "@mantine/core";
import {IconMinus, IconPlus} from "@tabler/icons-react";
import {t} from "@lingui/macro";
import {useState} from "react";
import {CheckoutRequirements, FerryDirection} from "../../../../api/order.client.ts";
import {formatDateWithLocale, isSameDayInTimezone} from "../../../../utilites/dates.ts";
import {formatCurrency} from "../../../../utilites/currency.ts";
import {splitHttpLinks} from "../../../../utilites/splitHttpLinks.ts";
import {getFerrySailingCardPresentation} from "./ferrySailingCardUtils.ts";
import {
    FerryBackupSelection,
    FerryBackupSelections,
    FerrySelections,
    FerryWaitlistSelections,
    getAssignedCount,
    getSailingIndices,
    missingPendingBackupChoices,
    setSailingCount,
} from "./ferrySailingSelections.ts";
import classes from "./CollectInformation.module.scss";

export {ferrySelectionsValid} from "./ferrySailingSelections.ts";
export type {FerryBackupSelections, FerrySelections, FerryWaitlistSelections} from "./ferrySailingSelections.ts";

const directions: FerryDirection[] = ['OUTBOUND', 'RETURN'];
const symbols: Record<string, string> = {circle: '●', triangle: '▲', square: '■', diamond: '◆', star: '★'};

export const CheckoutFerries = ({requirements, indices, names, selections, backups, waitlistSelections, onChange, onBackupChange, onWaitlistChange, timezone, currency}: {
    requirements: CheckoutRequirements;
    indices: number[];
    names: Record<number, string>;
    selections: FerrySelections;
    backups: FerryBackupSelections;
    waitlistSelections: FerryWaitlistSelections;
    onChange: (selections: FerrySelections) => void;
    onBackupChange: (selections: FerryBackupSelections) => void;
    onWaitlistChange: (selections: FerryWaitlistSelections) => void;
    timezone: string;
    currency: string;
}) => {
    const [sameBoats, setSameBoats] = useState(true);

    const setSame = (checked: boolean) => {
        setSameBoats(checked);
        if (!checked) return;
        const first = selections[indices[0]] ?? {};
        const shared: FerrySelections[number] = {};
        const sharedBackup: FerryBackupSelections[number] = {};
        directions.forEach(direction => {
            const sailing = requirements.sailings[direction].find(item => item.id === first[direction]);
            if (sailing && sailing.remaining_seats >= indices.length) {
                shared[direction] = sailing.id;
                const backupSelection = backups[indices[0]]?.[direction];
                if (backupSelection === "REFUND") sharedBackup[direction] = "REFUND";
                else {
                    const backup = requirements.sailings[direction].find(item => item.id === backupSelection);
                    if (backup?.confirmation_status === "CONFIRMED") sharedBackup[direction] = backup.id;
                }
            }
        });
        onChange(Object.fromEntries(indices.map(index => [index, {...shared}])));
        onBackupChange(Object.fromEntries(indices.map(index => [index, {...sharedBackup}])));
    };

    const splitBoats = !sameBoats && indices.length > 1;
    const leadIndex = indices[0];
    const ticketCount = indices.length;
    const missingBackupChoices = missingPendingBackupChoices(requirements, indices, selections, backups);
    const allPendingSailings = directions.flatMap(pendingDirection =>
        requirements.sailings[pendingDirection].filter(sailing => sailing.is_provisional)
    );
    const confirmByDates = allPendingSailings.map(sailing =>
        sailing.confirmation_deadline_at
            ? formatDateWithLocale(sailing.confirmation_deadline_at, 'shortDate', timezone)
            : null
    );
    const uniformConfirmByDate = new Set(confirmByDates).size <= 1;
    const commonConfirmByDate = uniformConfirmByDate ? confirmByDates[0] : null;
    const refundWindows = allPendingSailings.map(sailing => sailing.refund_window_hours);
    const uniformRefundWindow = new Set(refundWindows).size <= 1;
    const firstRefundWindowHours = refundWindows[0];
    const commonRefundWindow = uniformRefundWindow && firstRefundWindowHours != null
        ? t`${firstRefundWindowHours} hours`
        : t`the sailing-specific window below`;
    const introConfirmByDate = commonConfirmByDate ?? t`their confirm-by dates`;
    const headingConfirmByDate = commonConfirmByDate ?? t`the sailing's confirm-by date`;

    const select = (direction: FerryDirection, id: number) => {
        const next = {...selections};
        indices.forEach(target => {
            next[target] = {...next[target], [direction]: id};
        });
        onChange(next);
        if (requirements.sailings[direction].find(item => item.id === id)?.is_provisional === false) {
            const nextBackups = {...backups};
            indices.forEach(target => {
                nextBackups[target] = {...nextBackups[target]};
                delete nextBackups[target][direction];
            });
            onBackupChange(nextBackups);
        }
    };

    const changeCount = (direction: FerryDirection, sailingId: number, count: number) => {
        const next = setSailingCount(requirements, indices, selections, backups, direction, sailingId, count);
        onChange(next.selections);
        onBackupChange(next.backups);
    };

    const selectBackup = (direction: FerryDirection, sailingId: number, id: FerryBackupSelection | null) => {
        const targets = splitBoats ? getSailingIndices(indices, selections, direction, sailingId) : indices;
        const next = {...backups};
        targets.forEach(target => {
            next[target] = {...next[target]};
            if (id == null) delete next[target][direction];
            else next[target][direction] = id;
        });
        onBackupChange(next);
    };

    const updateWaitlist = (
        direction: FerryDirection,
        sailingId: number,
        preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP' | null,
    ) => {
        const next = {...waitlistSelections};
        indices.forEach(target => {
            const current = {...(next[target] ?? {})};
            if (preference === null) {
                if (current[direction]?.sailing_id === sailingId) delete current[direction];
            } else {
                current[direction] = {sailing_id: sailingId, preference};
            }
            next[target] = current;
        });
        onWaitlistChange(next);
    };

    return <Stack mt="lg">
        <Text fw={700} size="lg">{t`Ferry selections`}</Text>
        {directions.some(direction => requirements.sailings[direction].some(sailing => sailing.arrives_at)) &&
            <Text size="sm" c="dimmed">{t`Arrival times are estimates only and depend on boarding progress and sea conditions.`}</Text>}
        {indices.length > 1 && <Switch
            label={t`Same boats for everyone in my group`}
            checked={sameBoats}
            onChange={event => setSame(event.currentTarget.checked)}
        />}
        {directions.map(direction => {
            if (requirements.sailings[direction].length === 0) {
                return null;
            }

            const assignedCount = getAssignedCount(requirements, indices, selections, direction);

            return <Stack key={direction} gap="xs">
            <Text fw={600}>{direction === 'OUTBOUND' ? t`Getting there` : t`Getting back`}</Text>
            {splitBoats && <Text
                size="sm"
                fw={500}
                c={assignedCount === ticketCount ? 'green' : 'orange'}
                aria-live="polite"
            >
                {t`Total assigned: ${assignedCount} / ${ticketCount}`}
            </Text>}
            {requirements.sailings[direction].some(sailing => sailing.is_provisional) && <details className={classes.pendingSailingHelp}>
                <summary>{t`What are “pending” sailings?`}</summary>
                <div className={classes.pendingSailingHelpDetails}>
                    <Text size="sm">
                        {t`“Pending” sailings will run if enough guests book before ${introConfirmByDate}. Reserve your ticket first, then check your email regularly for updates.`}
                    </Text>
                    <Text size="sm">
                        <strong>{t`If minimum passengers are reached before ${headingConfirmByDate}:`}</strong>{' '}
                        {t`You’ll be notified by email and moved to that sailing automatically.`}
                    </Text>
                    <Text size="sm">
                        <strong>{t`If minimum passengers are NOT reached before ${headingConfirmByDate}:`}</strong>{' '}
                        {t`The sailing will be cancelled. You can either take another ferry or get a refund:`}
                    </Text>
                    <Text size="sm">
                        {t`(a) Reserve a backup sailing below: choose from a confirmed sailing. If the pending sailing doesn’t happen, you’ll be moved to this backup by default. If you’d prefer a refund, you can request one within ${commonRefundWindow} of the cancellation email.`}
                    </Text>
                    <Text size="sm">
                        {t`(b) “Refund my ticket if this sailing doesn’t happen”: for guests who can’t make other sailings. No backup seat will be reserved. Your refund is automatic — no action needed.`}
                    </Text>
                    <Text size="sm"><strong>{t`Refund rules`}</strong></Text>
                    <Text size="sm">
                        {t`Refunds are only available if your pending sailing is cancelled. If you can’t take an alternative sailing, you must request a refund within ${commonRefundWindow} of the cancellation email. If you already chose “Refund my ticket if this sailing doesn’t happen” at checkout, no action is needed.`}
                    </Text>
                    {!uniformConfirmByDate && allPendingSailings.map(sailing => {
                        if (!sailing.confirmation_deadline_at) {
                            return null;
                        }

                        const confirmByDateTime = formatDateWithLocale(sailing.confirmation_deadline_at, 'shortDateTime', timezone);

                        return <Text size="sm" key={`confirm-by-${sailing.id}-${sailing.direction}`}>
                            <strong>{sailing.departure_pier.name} · </strong>
                            {t`Confirm by ${confirmByDateTime}`}
                        </Text>;
                    })}
                    {!uniformRefundWindow && allPendingSailings.filter(sailing => sailing.refund_window_hours != null).map(sailing => {
                        const refundWindowHours = sailing.refund_window_hours;
                        const departureDateTime = formatDateWithLocale(sailing.departs_at, 'shortDateTime', timezone);

                        return <Text size="sm" key={`${sailing.id}-${sailing.direction}`}>
                            <strong>{sailing.departure_pier.name} · {departureDateTime}:</strong>{' '}
                            {t`${refundWindowHours} hours`}
                        </Text>;
                    })}
                </div>
            </details>}
            {requirements.sailings[direction].map(sailing => {
                const sailingIndices = getSailingIndices(indices, selections, direction, sailing.id);
                const count = sailingIndices.length;
                const full = sailing.remaining_seats <= 0;
                const disabled = full || ticketCount > sailing.remaining_seats;
                const selected = splitBoats ? count > 0 : selections[leadIndex]?.[direction] === sailing.id;
                const selectionIndex = splitBoats ? sailingIndices[0] : leadIndex;
                const backupSelection = backups[selectionIndex]?.[direction];
                const canAddSeat = count < sailing.remaining_seats
                    && getAssignedCount(requirements, indices, selections, direction) < ticketCount;
                const guestNames = sailingIndices
                    .map(guestIndex => {
                        const guestNumber = indices.indexOf(guestIndex) + 1;
                        return names[guestIndex] || t`Guest ${guestNumber}`;
                    })
                    .join(', ');
                const presentation = getFerrySailingCardPresentation(sailing, requirements.sailings[direction], selected);
                const waitlistSelection = waitlistSelections[leadIndex]?.[direction];
                const wantsWaitlist = waitlistSelection?.sailing_id === sailing.id;
                const sailingDate = formatDateWithLocale(sailing.departs_at, 'shortDateTime', timezone);
                const departureDate = formatDateWithLocale(sailing.departs_at, 'shortDate', timezone);
                const departureTime = formatDateWithLocale(sailing.departs_at, 'timeOnly', timezone);
                const arrivalTime = sailing.arrives_at
                    ? formatDateWithLocale(sailing.arrives_at, 'timeOnly', timezone)
                    : null;
                const arrivalDate = sailing.arrives_at && !isSameDayInTimezone(sailing.departs_at, sailing.arrives_at, timezone)
                    ? formatDateWithLocale(sailing.arrives_at, 'shortDate', timezone)
                    : null;
                const arrivalDateLabel = arrivalDate ? `${arrivalDate}, ` : '';
                const remainingSeats = sailing.remaining_seats;
                const pierName = sailing.departure_pier.name;
                const paidOptInCount = sailing.paid_opt_in_count;
                const minPassengers = sailing.min_passengers;
                const remainingPassengers = minPassengers == null ? null : Math.max(0, minPassengers - paidOptInCount);
                const confirmationDeadline = sailing.confirmation_deadline_at
                    ? formatDateWithLocale(sailing.confirmation_deadline_at, 'shortDate', timezone)
                    : null;
                const incompleteBackup = missingBackupChoices.some(choice =>
                    choice.sailingId === sailing.id && (
                        splitBoats ? sailingIndices.includes(choice.index) : indices.includes(choice.index)
                    )
                );
                const backupOptions = requirements.sailings[direction]
                    .filter(item => item.id !== sailing.id && item.confirmation_status === "CONFIRMED")
                    .map(item => ({
                        value: String(item.id),
                        label: `${formatDateWithLocale(item.departs_at, 'shortDateTime', timezone)} · ${item.departure_pier.name}`,
                        disabled: item.remaining_seats < (splitBoats ? count : ticketCount),
                    }));
                const sailingLabel = <div className={classes.ferrySailingLabel}>
                    <div className={classes.ferrySailingRow}>
                        <div className={classes.ferrySailingMain}>
                            <Text className={classes.ferrySailingDestination}>
                                {direction === 'RETURN' && <>{t`To`} </>}
                                <span style={{color: sailing.departure_pier.colour || undefined}}>
                                    {symbols[sailing.departure_pier.symbol ?? ''] ?? ''}
                                </span>{' '}
                                {sailing.departure_pier.name} ·{' '}
                                {direction === 'RETURN' && <Text component="span" size="xs" fw={400} c="dimmed">
                                    {t`departs island`}{' '}
                                </Text>}
                                {departureTime}
                            </Text>
                            {sailing.departure_pier.is_tbc && <Badge size="xs" variant="light">{t`TBC`}</Badge>}
                            {sailing.is_provisional && <Badge size="xs" variant="light" className={classes.pendingFerrySailingBadge}>{t`Pending`}</Badge>}
                        </div>
                        <Text size="xs" c="dimmed" className={classes.ferrySailingDate}>{departureDate}</Text>
                    </div>
                    {sailing.departure_pier.short_description && (
                        <Text size="sm" className={classes.ferryPierNote}>
                            {splitHttpLinks(sailing.departure_pier.short_description).map((part, index) =>
                                part.url
                                    ? <a key={index} href={part.url} target="_blank" rel="noopener noreferrer">{part.text}</a>
                                    : part.text
                            )}
                        </Text>
                    )}
                    {presentation.showPrice && <Text size="sm" c="dimmed">
                        {sailing.price > 0 ? formatCurrency(sailing.price, currency) : t`Included`}
                    </Text>}
                    {presentation.expanded && <Stack gap={2} className={classes.ferrySailingDetails}>
                        {sailing.arrives_at && arrivalTime && <Text size="sm" c="dimmed">
                            {departureDate} · {t`Est. arrival ${arrivalDateLabel}${arrivalTime}`}
                        </Text>}
                        {direction === 'RETURN' && sailing.arrival_label && <Text size="sm" c="dimmed">{t`Departing from`}: {sailing.arrival_label}</Text>}
                        {direction === 'OUTBOUND' && sailing.arrival_label && <Text size="sm" c="dimmed">{t`Arriving at`}: {sailing.arrival_label}</Text>}
                        {sailing.boat_name && <Text size="sm" c="dimmed">{sailing.boat_name}</Text>}
                        {sailing.description && <Text size="sm" className={classes.ferryDescription}>
                            {splitHttpLinks(sailing.description).map((part, index) =>
                                part.url
                                    ? <a key={index} href={part.url} target="_blank" rel="noopener noreferrer">{part.text}</a>
                                    : part.text
                            )}
                        </Text>}
                        {!sailing.is_provisional && <Text size="sm" c="dimmed">{t`${remainingSeats} seats remaining`}</Text>}
                        {presentation.pendingPassengerStatus === 'below-minimum' && minPassengers != null && <Text size="sm" c="dimmed">
                            {t`Pending minimum passengers: ${paidOptInCount} of ${minPassengers} booked so far`}
                        </Text>}
                        {presentation.pendingPassengerStatus === 'minimum-reached' && minPassengers != null && <Text size="sm" c="dimmed">
                            {t`Minimum reached (${paidOptInCount} of ${minPassengers}) — awaiting confirmation`}
                        </Text>}
                        {sailing.is_provisional && confirmationDeadline && <Text size="sm" c="dimmed">
                            {t`Confirm by ${confirmationDeadline}`}
                        </Text>}
                    </Stack>}
                    {sailing.is_provisional && !presentation.expanded && minPassengers != null && remainingPassengers != null && <>
                        <Text size="xs" c="dimmed" mt={4}>
                            {remainingPassengers === 1
                                ? t`Need 1 more passenger to run`
                                : t`Need ${remainingPassengers} more passengers to run`}
                            {!uniformConfirmByDate && confirmationDeadline && ` · ${t`confirm by ${confirmationDeadline}`}`}
                        </Text>
                        <progress
                            value={Math.min(paidOptInCount, minPassengers)}
                            max={minPassengers}
                            aria-label={t`${paidOptInCount} of ${minPassengers} passengers booked`}
                            style={{width: '100%'}}
                        />
                    </>}
                </div>;
                return <Card
                    key={sailing.id}
                    withBorder
                    className={[
                        classes.ferrySailingCard,
                        selected ? classes.selectedFerrySailingCard : '',
                        sailing.is_provisional ? classes.pendingFerrySailingCard : '',
                    ].filter(Boolean).join(' ')}
                >
                    {splitBoats ? <Group wrap="nowrap" align="flex-start" justify="space-between">
                        <div className={classes.ferrySailingCountLabel}>
                            {sailingLabel}
                            {count > 0 && <Text size="xs" c="dimmed" mt={4}>{guestNames}</Text>}
                        </div>
                        <Group gap={6} wrap="nowrap">
                            <ActionIcon
                                type="button"
                                variant="default"
                                disabled={count === 0}
                                aria-label={t`Remove a seat from ${pierName} · ${departureTime}`}
                                onClick={() => changeCount(direction, sailing.id, count - 1)}
                            >
                                <IconMinus size={16}/>
                            </ActionIcon>
                            <Text fw={700} w={24} ta="center" data-testid={`ferry-count-${sailing.id}`}>{count}</Text>
                            <ActionIcon
                                type="button"
                                variant="default"
                                disabled={!canAddSeat}
                                aria-label={t`Add a seat on ${pierName} · ${departureTime}`}
                                onClick={() => changeCount(direction, sailing.id, count + 1)}
                            >
                                <IconPlus size={16}/>
                            </ActionIcon>
                        </Group>
                    </Group> : <Radio
                        name={`ferry-${direction}`}
                        checked={selected}
                        disabled={disabled}
                        onChange={() => select(direction, sailing.id)}
                        label={sailingLabel}
                    />}
                    {selected && sailing.is_provisional && <>
                        <Select
                            mt="sm"
                            label={t`If the sailing cancels`}
                            placeholder={t`Select a guaranteed backup`}
                            error={incompleteBackup ? t`Select a backup sailing or refund option to continue.` : undefined}
                            data={[
                                ...backupOptions,
                                {value: "REFUND", label: t`Refund my ticket if this sailing doesn't happen`},
                            ]}
                            value={backupSelection == null ? null : String(backupSelection)}
                            onChange={value => selectBackup(
                                direction,
                                sailing.id,
                                value === null ? null : value === "REFUND" ? "REFUND" : Number(value),
                            )}
                            searchable
                        />
                        {typeof backupSelection === 'number' && <Text size="xs" c="dimmed" mt={4}>
                            {t`Reserve a backup seat on a confirmed sailing. If the pending sailing doesn't happen, you'll take the backup sailing.`}
                        </Text>}
                        {backupSelection === "REFUND" && <Text size="xs" c="dimmed" mt={4}>
                            {t`No backup seat will be reserved. For guests who can't make other sailings.`}
                        </Text>}
                    </>}
                    {full && <Stack mt="sm" gap="xs">
                        <Checkbox
                            label={t`Join the waitlist for ${sailingDate}`}
                            checked={wantsWaitlist}
                            onChange={event => updateWaitlist(
                                direction,
                                sailing.id,
                                event.currentTarget.checked
                                    ? waitlistSelection?.preference ?? 'ANY_SINGLE_SEAT'
                                    : null,
                            )}
                        />
                        {wantsWaitlist && <Text size="sm">
                            {t`You’ll be notified by email if a seat opens up. Once notified, you’ll have 12 hours to claim it.`}
                        </Text>}
                        {wantsWaitlist && indices.length > 1 && <Radio.Group
                            value={waitlistSelection?.preference ?? 'ANY_SINGLE_SEAT'}
                            onChange={value => updateWaitlist(
                                direction,
                                sailing.id,
                                value as 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP',
                            )}
                        >
                            <Stack gap={4}>
                                <Radio value="ANY_SINGLE_SEAT" label={t`Notify me if any single seat becomes available`}/>
                                <Radio value="WHOLE_GROUP" label={t`Only notify me when enough seats are available for the whole group`}/>
                            </Stack>
                        </Radio.Group>}
                        {wantsWaitlist && waitlistSelection?.preference === 'WHOLE_GROUP' && <Text size="sm">
                            {t`If fewer seats open than your group needs, single-seat offers may go to later waitlist entries.`}
                        </Text>}
                    </Stack>}
                </Card>;
            })}
        </Stack>;
        })}
    </Stack>;
};
