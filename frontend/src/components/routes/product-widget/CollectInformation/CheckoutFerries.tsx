import {Badge, Card, Radio, Stack, Switch, Text} from "@mantine/core";
import {t} from "@lingui/macro";
import {useState} from "react";
import {CheckoutRequirements, FerryDirection} from "../../../../api/order.client.ts";
import {formatDateWithLocale} from "../../../../utilites/dates.ts";
import {formatCurrency} from "../../../../utilites/currency.ts";

export type FerrySelections = Record<number, Partial<Record<FerryDirection, number>>>;

const directions: FerryDirection[] = ['OUTBOUND', 'RETURN'];
const symbols: Record<string, string> = {circle: '●', triangle: '▲', square: '■', diamond: '◆', star: '★'};

export const ferrySelectionsValid = (
    requirements: CheckoutRequirements,
    indices: number[],
    selections: FerrySelections,
) => directions.every(direction => {
    const sailings = requirements.sailings[direction];
    if (!sailings.length) return true;
    return indices.every(index => {
        const sailing = sailings.find(item => item.id === selections[index]?.[direction]);
        const selectedCount = indices.filter(i => selections[i]?.[direction] === sailing?.id).length;
        return !!sailing && sailing.price === 0 && selectedCount <= sailing.remaining_seats;
    });
});

export const CheckoutFerries = ({requirements, indices, selections, onChange, timezone, currency}: {
    requirements: CheckoutRequirements;
    indices: number[];
    selections: FerrySelections;
    onChange: (selections: FerrySelections) => void;
    timezone: string;
    currency: string;
}) => {
    const [sameBoats, setSameBoats] = useState(true);

    const setSame = (checked: boolean) => {
        setSameBoats(checked);
        if (!checked) return;
        const first = selections[indices[0]] ?? {};
        const shared: FerrySelections[number] = {};
        directions.forEach(direction => {
            const sailing = requirements.sailings[direction].find(item => item.id === first[direction]);
            if (sailing && sailing.price === 0 && sailing.remaining_seats >= indices.length) {
                shared[direction] = sailing.id;
            }
        });
        onChange(Object.fromEntries(indices.map(index => [index, {...shared}])));
    };

    const select = (index: number, direction: FerryDirection, id: number) => {
        const targets = sameBoats ? indices : [index];
        const next = {...selections};
        targets.forEach(target => {
            next[target] = {...next[target], [direction]: id};
        });
        onChange(next);
    };

    return <Stack mt="lg">
        <Text fw={700} size="lg">{t`Ferry selections`}</Text>
        {indices.length > 1 && <Switch
            label={t`Same boats for everyone in my group`}
            checked={sameBoats}
            onChange={event => setSame(event.currentTarget.checked)}
        />}
        {(sameBoats ? indices.slice(0, 1) : indices).map((index, guestIndex) => <Stack key={index} gap="sm">
            {!sameBoats && <Text fw={600}>{t`Guest ${guestIndex + 1}`}</Text>}
            {directions.map(direction => requirements.sailings[direction].length > 0 && <Stack key={direction} gap="xs">
                <Text fw={600}>{direction === 'OUTBOUND' ? t`Getting there` : t`Getting back`}</Text>
                {requirements.sailings[direction].map(sailing => {
                    const others = sameBoats ? 0 : indices.filter(i => i !== index && selections[i]?.[direction] === sailing.id).length;
                    const needed = sameBoats ? indices.length : 1;
                    const full = sailing.remaining_seats <= 0;
                    const disabled = full || sailing.price > 0 || others + needed > sailing.remaining_seats;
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
                                <Text size="sm">
                                    {full ? t`Full` : t`${sailing.remaining_seats} seats remaining`}
                                    {' · '}{sailing.price > 0
                                        ? `${formatCurrency(sailing.price, currency)} · ${t`Paid sailings are not supported in checkout yet`}`
                                        : t`Included`}
                                </Text>
                            </Stack>}
                        />
                    </Card>;
                })}
            </Stack>)}
        </Stack>)}
    </Stack>;
};
