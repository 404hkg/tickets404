import {Badge, Card, Checkbox, Radio, Select, Stack, Switch, Text} from "@mantine/core";
import {t} from "@lingui/macro";
import {useState} from "react";
import {CheckoutRequirements, FerryDirection} from "../../../../api/order.client.ts";
import {formatDateWithLocale} from "../../../../utilites/dates.ts";
import {formatCurrency} from "../../../../utilites/currency.ts";
import classes from "./CollectInformation.module.scss";

export type FerrySelections = Record<number, Partial<Record<FerryDirection, number>>>;
export type FerryBackupSelections = Record<number, Partial<Record<FerryDirection, number>>>;
export type FerryWaitlistSelections = Record<number, Partial<Record<FerryDirection, {
    sailing_id: number;
    preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP';
}>>>;

const directions: FerryDirection[] = ['OUTBOUND', 'RETURN'];
const symbols: Record<string, string> = {circle: '●', triangle: '▲', square: '■', diamond: '◆', star: '★'};

export const ferrySelectionsValid = (
    requirements: CheckoutRequirements,
    indices: number[],
    selections: FerrySelections,
    backups: FerryBackupSelections,
) => directions.every(direction => {
    const sailings = requirements.sailings[direction];
    if (!sailings.length) return true;
    return indices.every(index => {
        const sailing = sailings.find(item => item.id === selections[index]?.[direction]);
        const selectedCount = indices.filter(i => selections[i]?.[direction] === sailing?.id).length;
        const backup = requirements.sailings[direction].find(item => item.id === backups[index]?.[direction]);
        const backupCount = indices.filter(i => backups[i]?.[direction] === backup?.id).length;
        return !!sailing && selectedCount <= sailing.remaining_seats
            && (!sailing.is_provisional || (!!backup && backup.confirmation_status === "CONFIRMED"
                && backupCount <= backup.remaining_seats));
    });
});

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
                const backup = requirements.sailings[direction].find(item => item.id === backups[indices[0]]?.[direction]);
                if (backup?.confirmation_status === "CONFIRMED") sharedBackup[direction] = backup.id;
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

    const selectBackup = (index: number, direction: FerryDirection, id: number | null) => {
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
        {(sameBoats ? indices.slice(0, 1) : indices).map((index, guestIndex) => <Stack key={index} gap="sm">
            {!sameBoats && <Text className={classes.ferryGuestHeader}>{names[index] || t`Guest ${guestIndex + 1}`}</Text>}
            {directions.map(direction => requirements.sailings[direction].length > 0 && <Stack key={direction} gap="xs">
                <Text fw={600}>{direction === 'OUTBOUND' ? t`Getting there` : t`Getting back`}</Text>
                {requirements.sailings[direction].map(sailing => {
                    const others = sameBoats ? 0 : indices.filter(i => i !== index && selections[i]?.[direction] === sailing.id).length;
                    const needed = sameBoats ? indices.length : 1;
                    const full = sailing.remaining_seats <= 0;
                    const disabled = full || others + needed > sailing.remaining_seats;
                    const waitlistSelection = waitlistSelections[index]?.[direction];
                    const wantsWaitlist = waitlistSelection?.sailing_id === sailing.id;
                    const sailingDate = formatDateWithLocale(sailing.departs_at, 'shortDateTime', timezone);
                    const backupOptions = requirements.sailings[direction]
                        .filter(item => item.id !== sailing.id && item.confirmation_status === "CONFIRMED")
                        .map(item => ({
                            value: String(item.id),
                            label: `${formatDateWithLocale(item.departs_at, 'shortDateTime', timezone)} · ${item.departure_pier.name}`,
                            disabled: item.remaining_seats < (sameBoats ? indices.length : 1),
                        }));
                    return <Card key={sailing.id} withBorder padding="sm">
                        <Radio
                            name={`ferry-${index}-${direction}`}
                            checked={selections[index]?.[direction] === sailing.id}
                            disabled={disabled}
                            onChange={() => select(index, direction, sailing.id)}
                            label={<Stack gap={2}>
                                {direction === 'RETURN' && sailing.arrival_label && <Text size="sm">{t`Departing from`}: {sailing.arrival_label}</Text>}
                                <Text fw={600}>
                                    {direction === 'OUTBOUND' ? t`Departing from` : t`Arriving at`}: {' '}
                                    <span style={{color: sailing.departure_pier.colour || undefined}}>{symbols[sailing.departure_pier.symbol ?? ''] ?? ''} </span>
                                    {sailing.departure_pier.name} {sailing.departure_pier.is_tbc && <Badge size="xs" variant="light">{t`TBC`}</Badge>}
                                </Text>
                                {direction === 'OUTBOUND' && sailing.arrival_label && <Text size="sm">{t`Arriving at`}: {sailing.arrival_label}</Text>}
                                <Text size="sm">
                                    {formatDateWithLocale(sailing.departs_at, 'shortDateTime', timezone)}
                                    {sailing.arrives_at && ` – ${formatDateWithLocale(sailing.arrives_at, 'shortDateTime', timezone)}`}
                                    {sailing.boat_name && ` · ${sailing.boat_name}`}
                                </Text>
                                {sailing.description && <Text size="sm">{sailing.description}</Text>}
                                {sailing.is_provisional && sailing.min_passengers != null && <>
                                    <Text size="sm">{t`${sailing.paid_opt_in_count} / ${sailing.min_passengers} passengers needed`}</Text>
                                    {sailing.confirmation_deadline_at && <Text size="sm">{t`Decision by ${formatDateWithLocale(sailing.confirmation_deadline_at, 'shortDateTime', timezone)}`}</Text>}
                                </>}
                                <Text size="sm">
                                    {full ? t`Full` : t`${sailing.remaining_seats} seats remaining`}
                                    {' · '}{sailing.price > 0 ? formatCurrency(sailing.price, currency) : t`Included`}
                                </Text>
                            </Stack>}
                        />
                        {selections[index]?.[direction] === sailing.id && sailing.is_provisional && <Select
                            mt="sm"
                            label={t`Confirmed backup sailing`}
                            placeholder={t`Select a guaranteed backup`}
                            data={backupOptions}
                            value={backups[index]?.[direction] ? String(backups[index][direction]) : null}
                            onChange={value => selectBackup(index, direction, value === null ? null : Number(value))}
                            searchable
                        />}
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
        </Stack>)}
    </Stack>;
};
