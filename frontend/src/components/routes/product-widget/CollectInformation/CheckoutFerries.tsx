import {Badge, Card, Checkbox, Radio, Select, Stack, Switch, Text} from "@mantine/core";
import {t} from "@lingui/macro";
import {useState} from "react";
import {CheckoutRequirements, FerryDirection} from "../../../../api/order.client.ts";
import {formatDateWithLocale, isSameDayInTimezone} from "../../../../utilites/dates.ts";
import {formatCurrency} from "../../../../utilites/currency.ts";
import {getFerrySailingCardPresentation} from "./ferrySailingCardUtils.ts";
import {
    FerryBackupSelection,
    FerryBackupSelections,
    FerrySelections,
    FerryWaitlistSelections,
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

    const select = (index: number, direction: FerryDirection, id: number) => {
        const targets = sameBoats ? indices : [index];
        const next = {...selections};
        targets.forEach(target => {
            next[target] = {...next[target], [direction]: id};
        });
        onChange(next);
        if (requirements.sailings[direction].find(item => item.id === id)?.is_provisional === false) {
            const nextBackups = {...backups};
            targets.forEach(target => {
                nextBackups[target] = {...nextBackups[target]};
                delete nextBackups[target][direction];
            });
            onBackupChange(nextBackups);
        }
    };

    const selectBackup = (index: number, direction: FerryDirection, id: FerryBackupSelection | null) => {
        const targets = sameBoats ? indices : [index];
        const next = {...backups};
        targets.forEach(target => {
            next[target] = {...next[target]};
            if (id == null) delete next[target][direction];
            else next[target][direction] = id;
        });
        onBackupChange(next);
    };

    const updateWaitlist = (
        index: number,
        direction: FerryDirection,
        sailingId: number,
        preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP' | null,
    ) => {
        const targets = sameBoats ? indices : [index];
        const next = {...waitlistSelections};
        targets.forEach(target => {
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

    const setWaitlistPreference = (
        index: number,
        direction: FerryDirection,
        sailingId: number,
        preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP',
    ) => {
        const targets = sameBoats ? indices : [index];
        const next = {...waitlistSelections};
        targets.forEach(target => {
            next[target] = {
                ...(next[target] ?? {}),
                [direction]: {sailing_id: sailingId, preference},
            };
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
        {(sameBoats ? indices.slice(0, 1) : indices).map((index, guestIndex) => {
            const guestNumber = guestIndex + 1;
            const guestLabel = names[index] || t`Guest ${guestNumber}`;
            return <Stack key={index} gap="sm">
            {!sameBoats && <Text className={classes.ferryGuestHeader}>{guestLabel}</Text>}
            {directions.map(direction => requirements.sailings[direction].length > 0 && <Stack key={direction} gap="xs">
                <Text fw={600}>{direction === 'OUTBOUND' ? t`Getting there` : t`Getting back`}</Text>
                {requirements.sailings[direction].some(sailing => sailing.is_provisional) && <details className={classes.pendingSailingHelp}>
                    <summary>{t`How do pending sailings work?`}</summary>
                    <div className={classes.pendingSailingHelpDetails}>
                        <Text size="sm">
                            <strong>{t`Minimum passengers:`}</strong>{' '}
                            {t`A pending sailing only runs if it reaches its required passenger minimum by the Confirm by date.`}
                        </Text>
                        <Text size="sm">
                            <strong>{t`Backup sailing:`}</strong>{' '}
                            {t`If you choose a pending sailing, you can select a confirmed backup sailing or choose a refund if the sailing does not run.`}
                        </Text>
                        <Text size="sm">
                            <strong>{t`Refund rules:`}</strong>{' '}
                            {t`If a pending sailing does not run, guests who choose a refund or cannot take an alternative sailing follow the event's configured refund window. Refund claims may need to be submitted within the configured window after the sailing is marked as not running.`}
                        </Text>
                    </div>
                </details>}
                {requirements.sailings[direction].map(sailing => {
                    const others = sameBoats ? 0 : indices.filter(i => i !== index && selections[i]?.[direction] === sailing.id).length;
                    const needed = sameBoats ? indices.length : 1;
                    const full = sailing.remaining_seats <= 0;
                    const disabled = full || others + needed > sailing.remaining_seats;
                    const selected = selections[index]?.[direction] === sailing.id;
                    const presentation = getFerrySailingCardPresentation(sailing, requirements.sailings[direction], selected);
                    const waitlistSelection = waitlistSelections[index]?.[direction];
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
                    const paidOptInCount = sailing.paid_opt_in_count;
                    const minPassengers = sailing.min_passengers;
                    const confirmationDeadline = sailing.confirmation_deadline_at
                        ? formatDateWithLocale(sailing.confirmation_deadline_at, 'shortDateTime', timezone)
                        : null;
                    const backupOptions = requirements.sailings[direction]
                        .filter(item => item.id !== sailing.id && item.confirmation_status === "CONFIRMED")
                        .map(item => ({
                            value: String(item.id),
                            label: `${formatDateWithLocale(item.departs_at, 'shortDateTime', timezone)} · ${item.departure_pier.name}`,
                            disabled: item.remaining_seats < (sameBoats ? indices.length : 1),
                        }));
                    return <Card
                        key={sailing.id}
                        withBorder
                        className={[
                            classes.ferrySailingCard,
                            selected ? classes.selectedFerrySailingCard : '',
                            sailing.is_provisional ? classes.pendingFerrySailingCard : '',
                        ].filter(Boolean).join(' ')}
                    >
                        <Radio
                            name={`ferry-${index}-${direction}`}
                            checked={selected}
                            disabled={disabled}
                            onChange={() => select(index, direction, sailing.id)}
                            label={<div className={classes.ferrySailingLabel}>
                                <div className={classes.ferrySailingRow}>
                                    <div className={classes.ferrySailingMain}>
                                        <Text className={classes.ferrySailingDestination}>
                                            {direction === 'RETURN' && <>{t`To`} </>}
                                            <span style={{color: sailing.departure_pier.colour || undefined}}>
                                                {symbols[sailing.departure_pier.symbol ?? ''] ?? ''}
                                            </span>{' '}
                                            {sailing.departure_pier.name} · {departureTime}
                                            {direction === 'RETURN' && <Text component="span" size="xs" c="dimmed">
                                                {' '}{t`boarding on the island`}
                                            </Text>}
                                        </Text>
                                        {sailing.departure_pier.is_tbc && <Badge size="xs" variant="light">{t`TBC`}</Badge>}
                                        {sailing.is_provisional && <Badge size="xs" color="yellow" variant="light">{t`Pending`}</Badge>}
                                    </div>
                                    <Text size="xs" c="dimmed" className={classes.ferrySailingDate}>{departureDate}</Text>
                                </div>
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
                                    {sailing.description && <Text size="sm" c="dimmed">{sailing.description}</Text>}
                                    <Text size="sm" c="dimmed">{t`${remainingSeats} seats remaining`}</Text>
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
                            </div>}
                        />
                        {selected && sailing.is_provisional && <>
                            <Select
                                mt="sm"
                                label={t`Confirmed backup sailing`}
                                placeholder={t`Select a guaranteed backup`}
                                data={[
                                    ...backupOptions,
                                    {value: "REFUND", label: t`Refund my ticket if this sailing doesn't happen`},
                                ]}
                                value={backups[index]?.[direction] == null ? null : String(backups[index][direction])}
                                onChange={value => selectBackup(
                                    index,
                                    direction,
                                    value === null ? null : value === "REFUND" ? "REFUND" : Number(value),
                                )}
                                searchable
                            />
                            {backups[index]?.[direction] === "REFUND" && <Text size="xs" c="dimmed" mt={4}>
                                {t`No backup seat will be reserved. For guests who cannot make any earlier or other sailing.`}
                            </Text>}
                        </>}
                        {full && <Stack mt="sm" gap="xs">
                            <Checkbox
                                label={t`Join the waitlist for ${sailingDate}`}
                                checked={wantsWaitlist}
                                onChange={event => updateWaitlist(
                                    index,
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
                                onChange={value => setWaitlistPreference(
                                    index,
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
            </Stack>)}
            </Stack>;
        })}
    </Stack>;
};
