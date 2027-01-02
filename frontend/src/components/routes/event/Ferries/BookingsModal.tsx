import {t} from "@lingui/macro";
import {Alert, Badge, Button, Checkbox, Group, Select, Stack, Table, Text, TextInput} from "@mantine/core";
import dayjs from "dayjs";
import {useState} from "react";
import {ferryClient, FerryBooking, FerryPier, FerrySailing} from "../../../../api/ferry.client";
import {useFerryBookings, useMoveFerryBooking, useUpdateFerryBackupChoice} from "../../../../queries/useFerry";
import {IdParam} from "../../../../types";
import {prettyDate} from "../../../../utilites/dates";
import {downloadBinary} from "../../../../utilites/download";
import {showError, showSuccess} from "../../../../utilites/notifications";
import {Modal, ModalFooter} from "../../../common/Modal";
import {WriteAccess} from "../../../common/WriteAccess";

const symbols = {circle: "●", triangle: "▲", square: "■", diamond: "◆", star: "★"};

function StatusBadge({status}: {status: string | null}) {
    if (!status) return null;
    const labels: Record<string, string> = {
        COMPLETED: t`Completed`,
        CANCELLED: t`Cancelled`,
        RESERVED: t`Reserved`,
        CONFIRMED: t`Confirmed`,
        RELEASED: t`Released`,
        AWAITING_OFFLINE_PAYMENT: t`Awaiting offline payment`,
    };
    const color = status === "AWAITING_OFFLINE_PAYMENT" ? "orange" : status === "CANCELLED" ? "red" : status === "RESERVED" ? "blue" : ["COMPLETED", "CONFIRMED"].includes(status) ? "green" : "gray";
    return <Badge color={color} variant="light" style={{whiteSpace: "nowrap", maxWidth: "none"}}>{labels[status] ?? status.replaceAll("_", " ")}</Badge>;
}

function csvFilename(disposition: string | undefined, sailing: FerrySailing, timezone: string): string {
    const encoded = disposition?.match(/filename\*\s*=\s*UTF-8''([^;]+)/i)?.[1];
    const plain = disposition?.match(/filename\s*=\s*(?:"([^"]+)"|([^;]+))/i);
    let filename = plain?.[1] ?? plain?.[2]?.trim();
    if (encoded) {
        try {
            filename = decodeURIComponent(encoded.trim());
        } catch {
            filename = plain?.[1] ?? plain?.[2]?.trim();
        }
    }
    const safeFilename = filename && Array.from(filename, char =>
        char === "/" || char === "\\" || char.charCodeAt(0) < 32 ? "_" : char,
    ).join("");
    const departure = dayjs(sailing.departs_at).tz(timezone).format().slice(0, 16).replace("T", "-").replace(":", "");
    return safeFilename || `ferry-${sailing.direction.toLowerCase()}-${departure}.csv`;
}

export function BookingsModal({eventId, sailing, sailings, piers, timezone, onClose}: {
    eventId: IdParam; sailing: FerrySailing; sailings: FerrySailing[]; piers: FerryPier[];
    timezone: string; onClose: () => void;
}) {
    const bookings = useFerryBookings(eventId, sailing.id);
    const move = useMoveFerryBooking(eventId);
    const updateBackupChoice = useUpdateFerryBackupChoice(eventId);
    const [search, setSearch] = useState("");
    const [selected, setSelected] = useState<FerryBooking | null>(null);
    const [backupChoiceSelected, setBackupChoiceSelected] = useState<FerryBooking | null>(null);
    const [backupChoiceTarget, setBackupChoiceTarget] = useState<string | null>(null);
    const [target, setTarget] = useState<string | null>(null);
    const [allowOverbook, setAllowOverbook] = useState(false);
    const [notifyGuest, setNotifyGuest] = useState(true);
    const [exporting, setExporting] = useState(false);
    const needle = search.trim().toLocaleLowerCase();
    const rows = (bookings.data ?? []).filter(booking =>
        [booking.attendee_name, booking.email, booking.order_short_id, booking.ticket_name, booking.order_status, booking.booking_status, booking.pending_sailing?.pier_name]
            .some(value => value?.toLocaleLowerCase().includes(needle)),
    );
    const targets = sailings.filter(item => item.direction === sailing.direction && item.id !== sailing.id)
        .sort((a, b) => Date.parse(a.departs_at) - Date.parse(b.departs_at));
    const targetSailing = targets.find(item => String(item.id) === target);
    const targetPier = piers.find(pier => pier.id === targetSailing?.departure_pier_id);
    const backupChoiceOptions = targets.filter(item => item.confirmation_status === "CONFIRMED").map(item => {
        const pier = piers.find(candidate => candidate.id === item.departure_pier_id);
        return {
            value: String(item.id),
            label: `${pier?.name ?? t`Unknown pier`} · ${prettyDate(item.departs_at, timezone)} · ${t`Remaining seats`}: ${item.remaining_seats}`,
        };
    });
    backupChoiceOptions.push({value: "REFUND", label: t`Refund my ticket if this sailing doesn't happen`});
    const options = targets.map(item => {
        const pier = piers.find(candidate => candidate.id === item.departure_pier_id);
        return {
            value: String(item.id),
            label: [
                item.direction === "RETURN" && item.arrival_label ? `${t`Departing from`}: ${item.arrival_label}` : null,
                `${item.direction === "OUTBOUND" ? t`Departing from` : t`Arriving at`}: ${pier ? `${symbols[pier.symbol]} ${pier.name}` : t`Unknown pier`}`,
                item.direction === "OUTBOUND" && item.arrival_label ? `${t`Arriving at`}: ${item.arrival_label}` : null,
                prettyDate(item.departs_at, timezone),
                `${t`Remaining seats`}: ${item.remaining_seats}`,
            ].filter(Boolean).join(" · "),
        };
    });
    const fallbackLabel = (booking: FerryBooking) => {
        const backup = sailings.find(item => item.id === booking.backup_sailing_id);
        if (backup) {
            const label = [
                prettyDate(backup.departs_at, timezone),
                piers.find(pier => pier.id === backup.departure_pier_id)?.name,
                backup.boat_name,
            ].filter(Boolean).join(" · ");
            return t`Backup sailing: ${label}`;
        }
        if (booking.provisional_status === "CANCELLED_NOT_MET" && booking.refund_if_not_running) {
            return t`Refund fallback selected at checkout`;
        }
        return booking.provisional_status && booking.refund_if_not_running ? t`Refund if cancelled` : null;
    };
    const resetMove = () => {
        setSelected(null);
        setBackupChoiceSelected(null);
        setTarget(null);
        setAllowOverbook(false);
        setNotifyGuest(true);
    };
    const resetBackupChoice = () => {
        setBackupChoiceSelected(null);
        setBackupChoiceTarget(null);
    };

    return <Modal opened onClose={onClose} heading={t`Ferry bookings`} size="xl">
        <Stack>
            <Group justify="space-between">
                <TextInput label={t`Search`} value={search} onChange={event => setSearch(event.currentTarget.value)}/>
                <Button variant="default" loading={exporting} onClick={async () => {
                    setExporting(true);
                    try {
                        const response = await ferryClient.exportBookings(eventId, sailing.id);
                        downloadBinary(response.data, csvFilename(response.headers["content-disposition"], sailing, timezone));
                    } catch {
                        showError(t`Export failed. Please try again.`);
                    } finally {
                        setExporting(false);
                    }
                }}>{t`Download CSV`}</Button>
            </Group>
            {bookings.isLoading && <Text>{t`Loading...`}</Text>}
            {bookings.isError && <Alert color="red">{t`We couldn't load the data. Please try again.`}</Alert>}
            {bookings.isSuccess && (rows.length === 0 ? <Text>{t`No results found`}</Text> :
                <Table.ScrollContainer minWidth={700}>
                    <Table>
                        <Table.Thead><Table.Tr>
                            <Table.Th>{t`Name`}</Table.Th><Table.Th>{t`Email`}</Table.Th>
                            <Table.Th>{t`Order`}</Table.Th><Table.Th>{t`Order status`}</Table.Th>
                            <Table.Th>{t`Booking status`}</Table.Th><Table.Th>{t`Ticket`}</Table.Th><Table.Th/>
                        </Table.Tr></Table.Thead>
                        <Table.Tbody>{rows.map(booking => <Table.Tr key={booking.id}>
                            <Table.Td>{booking.attendee_name}</Table.Td><Table.Td>{booking.email}</Table.Td>
                            <Table.Td>{booking.order_short_id}</Table.Td><Table.Td><StatusBadge status={booking.order_status}/></Table.Td>
                            <Table.Td><StatusBadge status={booking.booking_status}/>
                                {booking.pending_sailing && <Badge color="yellow" variant="light">{t`Pending sailing`}</Badge>}
                                {booking.provisional_status && <Badge color="yellow" variant="light">
                                    {booking.provisional_status === "OPTED_IN" ? t`Opted in (provisional)`
                                        : booking.provisional_status === "CANCELLED_NOT_MET" ? t`Pending sailing cancelled` : t`Pending confirmation`}
                                </Badge>}
                                {booking.pending_sailing && <Text size="xs">{t`Pending sailing`}: {booking.pending_sailing.pier_name} · {prettyDate(booking.pending_sailing.departs_at, timezone)}</Text>}
                                {fallbackLabel(booking) && <Text size="xs">{fallbackLabel(booking)}</Text>}
                                {booking.booking_status === "RELEASED" && booking.refund_if_not_running && <Text size="xs">{t`Refund fallback selected at checkout`}</Text>}
                            </Table.Td><Table.Td>{booking.ticket_name}</Table.Td>
                            <Table.Td>
                                {booking.booking_status !== "RELEASED" && booking.ferry_sailing_id === sailing.id && <WriteAccess><Button variant="subtle" onClick={() => {resetMove(); setSelected(booking);}}>{t`Move booking`}</Button></WriteAccess>}
                                {booking.can_edit_backup_choice && <WriteAccess><Button variant="subtle" onClick={() => {
                                    setSelected(null);
                                    setBackupChoiceSelected(booking);
                                    setBackupChoiceTarget(booking.refund_if_not_running ? "REFUND" : String(booking.backup_sailing_id ?? ""));
                                }}>{t`Edit backup choice`}</Button></WriteAccess>}
                            </Table.Td>
                        </Table.Tr>)}</Table.Tbody>
                    </Table>
                </Table.ScrollContainer>)}
            {selected && <WriteAccess><form onSubmit={async event => {
                event.preventDefault();
                if (!targetSailing || (targetSailing.remaining_seats <= 0 && !allowOverbook)) return;
                try {
                    await move.mutateAsync({bookingId: selected.id, targetSailingId: Number(target), allowOverbook, notifyGuest});
                    showSuccess(t`Booking moved`);
                    resetMove();
                } catch {
                    showError(t`Something went wrong. Please try again.`);
                }
            }}>
                <Text fw={600}>{t`Move booking`}: {selected.attendee_name}</Text>
                <Select label={t`Target sailing`} data={options} value={target} onChange={value => {setTarget(value); setAllowOverbook(false);}} searchable required
                    leftSection={targetPier && <Text c={targetPier.colour}>{symbols[targetPier.symbol]}</Text>}
                    renderOption={({option}) => {
                        const item = targets.find(candidate => String(candidate.id) === option.value);
                        const pier = piers.find(candidate => candidate.id === item?.departure_pier_id);
                        return <Text><Text component="span" c={pier?.colour}>{pier ? symbols[pier.symbol] : ""}</Text> {option.label.replace(/^[●▲■◆★] /, "")}</Text>;
                    }}/>
                {targetSailing && targetSailing.remaining_seats <= 0 && <Alert color="orange">
                    <Text>{t`Remaining seats`}: {targetSailing.remaining_seats}</Text>
                    <Checkbox label={t`Allow overbooking`} checked={allowOverbook} onChange={event => setAllowOverbook(event.currentTarget.checked)}/>
                </Alert>}
                <Checkbox label={t`Resend updated email to guest`} checked={notifyGuest} onChange={event => setNotifyGuest(event.currentTarget.checked)}/>
                <ModalFooter>
                    <Button type="button" variant="default" onClick={resetMove}>{t`Cancel`}</Button>
                    <Button type="submit" disabled={!targetSailing || (targetSailing.remaining_seats <= 0 && !allowOverbook)} loading={move.isPending}>{t`Move booking`}</Button>
                </ModalFooter>
            </form></WriteAccess>}
            {backupChoiceSelected && <WriteAccess><form onSubmit={async event => {
                event.preventDefault();
                if (!backupChoiceTarget) return;
                try {
                    await updateBackupChoice.mutateAsync({
                        bookingId: backupChoiceSelected.id,
                        backupSailingId: backupChoiceTarget === "REFUND" ? null : Number(backupChoiceTarget),
                    });
                    showSuccess(t`Backup choice updated`);
                    resetBackupChoice();
                } catch {
                    showError(t`Could not update backup choice`);
                }
            }}>
                <Text fw={600}>{t`Edit backup choice`}: {backupChoiceSelected.attendee_name}</Text>
                <Select label={t`Backup sailing`} data={backupChoiceOptions} value={backupChoiceTarget} onChange={setBackupChoiceTarget} required/>
                <ModalFooter>
                    <Button type="button" variant="default" onClick={resetBackupChoice}>{t`Cancel`}</Button>
                    <Button type="submit" loading={updateBackupChoice.isPending}>{t`Save backup choice`}</Button>
                </ModalFooter>
            </form></WriteAccess>}
        </Stack>
    </Modal>;
}
