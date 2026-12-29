import {t} from "@lingui/macro";
import {Alert, Badge, Button, Group, Table, Text} from "@mantine/core";
import {FerrySailing} from "../../../../api/ferry.client";
import {useFerryWaitlist, useUpdateFerryWaitlistEntry} from "../../../../queries/useFerry";
import {IdParam} from "../../../../types";
import {showError, showSuccess} from "../../../../utilites/notifications";
import {Modal} from "../../../common/Modal";
import {WriteAccess} from "../../../common/WriteAccess";

const statuses: Record<string, string> = {
    WAITING: t`Waiting`,
    OFFERED: t`Offered`,
    EXPIRED_KEPT_FIRST: t`Expired, kept first`,
    PAUSED: t`Paused`,
    CLAIMED: t`Claimed`,
    LEFT: t`Left`,
};

export function WaitlistModal({eventId, sailing, onClose}: {
    eventId: IdParam;
    sailing: FerrySailing;
    onClose: () => void;
}) {
    const queue = useFerryWaitlist(eventId, sailing.id);
    const update = useUpdateFerryWaitlistEntry(eventId, sailing.id);

    return <Modal opened onClose={onClose} heading={t`Ferry waitlist`} size="xl">
        {queue.isError && <Alert color="red">{t`Could not load the waitlist. Please try again.`}</Alert>}
        {queue.isLoading ? <Text>{t`Loading...`}</Text> : (queue.data?.length ?? 0) === 0
            ? <Text>{t`No one is on this waitlist.`}</Text>
            : <Table.ScrollContainer minWidth={900}>
                <Table>
                    <Table.Thead><Table.Tr>
                        <Table.Th>{t`Position`}</Table.Th>
                        <Table.Th>{t`Attendees`}</Table.Th>
                        <Table.Th>{t`Order`}</Table.Th>
                        <Table.Th>{t`Group preference`}</Table.Th>
                        <Table.Th>{t`Missed offers`}</Table.Th>
                        <Table.Th>{t`Status`}</Table.Th>
                        <Table.Th>{t`Offer expires`}</Table.Th>
                        <Table.Th/>
                    </Table.Tr></Table.Thead>
                    <Table.Tbody>{queue.data?.map(entry => (
                        <Table.Tr key={entry.id}>
                            <Table.Td>#{entry.position}</Table.Td>
                            <Table.Td>{entry.attendees.map(attendee => attendee.name).filter(Boolean).join(", ")}</Table.Td>
                            <Table.Td>{entry.order_short_id ?? t`Hidden`}</Table.Td>
                            <Table.Td>{entry.preference === "WHOLE_GROUP" ? t`Whole group` : t`Any single seat`}</Table.Td>
                            <Table.Td>{entry.missed_offers_count}</Table.Td>
                            <Table.Td><Badge>{statuses[entry.status] ?? entry.status}</Badge></Table.Td>
                            <Table.Td>{entry.offer_expires_at ?? "—"}</Table.Td>
                            <Table.Td><WriteAccess>
                                {["WAITING", "OFFERED", "EXPIRED_KEPT_FIRST"].includes(entry.status)
                                    ? <Button size="xs" color="red" variant="light" loading={update.isPending} onClick={() =>
                                        update.mutate({entryId: entry.id, status: "LEFT"}, {
                                            onSuccess: () => showSuccess(t`Waitlist entry removed`),
                                            onError: () => showError(t`Could not remove the waitlist entry.`),
                                        })
                                    }>{t`Remove`}</Button>
                                    : ["LEFT", "PAUSED"].includes(entry.status)
                                        ? <Button size="xs" variant="light" loading={update.isPending} onClick={() =>
                                            update.mutate({entryId: entry.id, status: "WAITING"}, {
                                                onSuccess: () => showSuccess(t`Waitlist entry rejoined`),
                                                onError: () => showError(t`Could not rejoin the waitlist entry.`),
                                            })
                                        }>{t`Rejoin at back`}</Button>
                                        : null}
                            </WriteAccess></Table.Td>
                        </Table.Tr>
                    ))}</Table.Tbody>
                </Table>
            </Table.ScrollContainer>}
        <Group justify="flex-end" mt="md"><Button variant="default" onClick={onClose}>{t`Close`}</Button></Group>
    </Modal>;
}
