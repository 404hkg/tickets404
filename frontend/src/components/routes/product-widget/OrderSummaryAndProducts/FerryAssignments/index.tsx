import {t} from "@lingui/macro";
import {Button, Paper, Select, Stack, Text, Title} from "@mantine/core";
import {useState} from "react";
import {FerryAssignmentDirection} from "../../../../../api/self-service.client.ts";
import {useUpdateFerryAssignmentsPublic} from "../../../../../mutations/useUpdateFerryAssignmentsPublic.ts";
import {useGetFerryAssignmentsPublic} from "../../../../../queries/useGetFerryAssignmentsPublic.ts";
import {IdParam} from "../../../../../types.ts";
import {prettyDate} from "../../../../../utilites/dates.ts";
import {showError, showSuccess} from "../../../../../utilites/notifications.tsx";

interface FerryAssignmentsProps {
    eventId: IdParam;
    orderShortId: string;
    timezone: string;
}

export const FerryAssignments = ({eventId, orderShortId, timezone}: FerryAssignmentsProps) => {
    const {data} = useGetFerryAssignmentsPublic(eventId, orderShortId);
    const update = useUpdateFerryAssignmentsPublic();
    const [changes, setChanges] = useState<Record<string, number>>({});

    if (!data?.directions.length) {
        return null;
    }

    const sailingOptions = ({sailings}: FerryAssignmentDirection, currentId: number) => sailings
        .filter(sailing => sailing.id === currentId || sailing.online_status !== "CLOSED")
        .map(sailing => {
            const label = `${prettyDate(sailing.departs_at, timezone, true)} · ${sailing.departure_pier.name}`;
            const held = sailing.held_seats;
            const remaining = sailing.is_offered ? sailing.remaining_seats : 0;
            return {
                value: String(sailing.id),
                label: `${label} · ${t`Your seats: ${held}`} · ${t`Free seats: ${remaining}`}`,
                disabled: held === 0 && remaining === 0,
            };
        });

    const save = () => {
        const assignments = Object.entries(changes).map(([key, sailingId]) => ({
            attendee_short_id: key.split(":")[0],
            sailing_id: sailingId,
        }));

        update.mutate({eventId, orderShortId, assignments}, {
            onSuccess: () => {
                setChanges({});
                showSuccess(t`Ferry assignments updated`);
            },
            onError: (error: any) => {
                showError(error?.response?.data?.errors?.assignments?.[0]
                    ?? error?.response?.data?.message
                    ?? t`Something went wrong. Please try again.`);
            },
        });
    };

    return <Paper withBorder radius="lg" p="md" mb="lg">
        <Stack>
            <div>
                <Title order={3} size="h4">{t`Who takes which sailing`}</Title>
                <Text size="sm" c="dimmed">
                    {t`Swap sailings between your guests, or move a guest to a sailing with free seats, before the change cutoff.`}
                </Text>
            </div>
            {data.directions.map(direction => <Stack key={direction.direction} gap="xs">
                <Text fw={600}>{direction.direction === "OUTBOUND" ? t`Getting there` : t`Getting back`}</Text>
                {direction.attendees.map(attendee => {
                    const key = `${attendee.short_id}:${direction.direction}`;
                    const current = direction.sailings.find(sailing => sailing.id === attendee.sailing_id);
                    return <Select
                        key={key}
                        label={`${attendee.first_name} ${attendee.last_name}`.trim()}
                        description={current?.online_status === "CLOSED" ? t`The change cutoff for this sailing has passed.` : null}
                        disabled={current?.online_status === "CLOSED"}
                        data={sailingOptions(direction, attendee.sailing_id)}
                        value={String(changes[key] ?? attendee.sailing_id)}
                        allowDeselect={false}
                        onChange={value => setChanges(previous => {
                            const next = {...previous};
                            if (Number(value) === attendee.sailing_id) {
                                delete next[key];
                            } else {
                                next[key] = Number(value);
                            }
                            return next;
                        })}
                    />;
                })}
            </Stack>)}
            <Button onClick={save} loading={update.isPending} disabled={Object.keys(changes).length === 0}>
                {t`Save ferry assignments`}
            </Button>
        </Stack>
    </Paper>;
};
