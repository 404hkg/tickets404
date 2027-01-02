import {t} from "@lingui/macro";
import {
    ActionIcon, Alert, Badge, Button, Checkbox, ColorInput, Group, NumberInput, Progress, Select,
    Stack, Table, Text, Textarea, TextInput, Title,
} from "@mantine/core";
import {useForm} from "@mantine/form";
import {IconArrowDown, IconArrowUp, IconCopy, IconPencil, IconTrash} from "@tabler/icons-react";
import dayjs from "dayjs";
import {useState} from "react";
import {useParams} from "react-router";
import {FerryDirection, FerryPier, FerrySailing, FerrySymbol} from "../../../../api/ferry.client";
import {useFormErrorResponseHandler} from "../../../../hooks/useFormErrorResponseHandler";
import {useAccess} from "../../../../hooks/useAccess";
import {useGetEvent} from "../../../../queries/useGetEvent";
import {useGetEvents} from "../../../../queries/useGetEvents";
import {useFerry} from "../../../../queries/useFerry";
import {confirmationDialog} from "../../../../utilites/confirmationDialog";
import {prettyDate} from "../../../../utilites/dates";
import {showError, showSuccess} from "../../../../utilites/notifications";
import {CreateButton} from "../../../common/CreateButton";
import {Modal, ModalFooter} from "../../../common/Modal";
import {PageBody} from "../../../common/PageBody";
import {PageTitle} from "../../../common/PageTitle";
import {RequirePermission, WriteAccess} from "../../../common/WriteAccess";
import {BookingsModal} from "./BookingsModal";
import {WaitlistModal} from "./WaitlistModal";

type FerryActions = ReturnType<typeof useFerry>;
const symbols: Record<FerrySymbol, string> = {circle: "●", triangle: "▲", square: "■", diamond: "◆", star: "★"};

function PierModal({pier, actions, onClose}: {pier: FerryPier | null; actions: FerryActions; onClose: () => void}) {
    const handleError = useFormErrorResponseHandler();
    const form = useForm({
        initialValues: {
            name: pier?.name ?? "",
            short_description: pier?.short_description ?? "",
            colour: pier?.colour ?? "#228be6",
            symbol: pier?.symbol ?? "circle" as FerrySymbol,
            is_tbc: pier?.is_tbc ?? false,
        },
        validate: {
            name: value => value.trim() ? null : t`Enter a pier name`,
            colour: value => /^#[0-9a-f]{6}$/i.test(value) ? null : t`Enter a valid hex colour`,
        },
    });

    return (
        <Modal opened onClose={onClose} heading={pier ? t`Edit Pier` : t`Add Pier`} size="md">
            <form onSubmit={form.onSubmit(async values => {
                try {
                    await actions.savePier.mutateAsync({
                        id: pier?.id,
                        pier: {...values, name: values.name.trim(), short_description: values.short_description.trim() || null},
                    });
                    showSuccess(pier ? t`Pier updated` : t`Pier added`);
                    onClose();
                } catch (error) {
                    handleError(form, error);
                }
            })}>
                <TextInput label={t`Name`} required {...form.getInputProps("name")}/>
                <TextInput label={t`Short description`} {...form.getInputProps("short_description")}/>
                <ColorInput label={t`Colour`} required format="hex" {...form.getInputProps("colour")}/>
                <Select label={t`Symbol`} required allowDeselect={false} data={[
                    {value: "circle", label: t`Circle`}, {value: "triangle", label: t`Triangle`},
                    {value: "square", label: t`Square`}, {value: "diamond", label: t`Diamond`},
                    {value: "star", label: t`Star`},
                ]} {...form.getInputProps("symbol")}/>
                <Checkbox label={t`To be confirmed`} {...form.getInputProps("is_tbc", {type: "checkbox"})}/>
                <ModalFooter>
                    <Button variant="default" onClick={onClose}>{t`Cancel`}</Button>
                    <Button type="submit" loading={actions.savePier.isPending}>{t`Save`}</Button>
                </ModalFooter>
            </form>
        </Modal>
    );
}

function SailingModal({sailing, duplicate, direction, piers, actions, timezone, onClose}: {
    sailing: FerrySailing | null; duplicate?: FerrySailing; direction: FerryDirection; piers: FerryPier[];
    actions: FerryActions; timezone: string; onClose: () => void;
}) {
    const handleError = useFormErrorResponseHandler();
    const {can} = useAccess();
    const canEditPrice = can("VIEW_FINANCIALS") && (!sailing || sailing.price != null);
    const initialSailing = sailing ?? duplicate;
    const form = useForm({
        initialValues: {
            direction: initialSailing?.direction ?? direction,
            departure_pier_id: initialSailing ? String(initialSailing.departure_pier_id) : "",
            departs_at: initialSailing ? dayjs(initialSailing.departs_at).tz(timezone).format().slice(0, 16) : "",
            arrives_at: initialSailing?.arrives_at ? dayjs(initialSailing.arrives_at).tz(timezone).format().slice(0, 16) : "",
            arrival_label: initialSailing?.arrival_label ?? "",
            boat_name: initialSailing?.boat_name ?? "",
            capacity: initialSailing?.capacity ?? 1,
            staff_hold: initialSailing?.staff_hold ?? 0,
            min_passengers: initialSailing?.min_passengers ?? null as number | null,
            confirmation_deadline_at: initialSailing?.confirmation_deadline_at ? dayjs(initialSailing.confirmation_deadline_at).tz(timezone).format().slice(0, 16) : "",
            include_processing_fee_on_refund: initialSailing?.include_processing_fee_on_refund ?? true,
            refund_window_hours: initialSailing?.refund_window_hours ?? null as number | null,
            change_cutoff_hours: initialSailing?.change_cutoff_hours ?? null as number | null,
            manifest_locked: initialSailing?.manifest_locked ?? false,
            description: initialSailing?.description ?? "",
            price: Number(initialSailing?.price ?? 0),
            is_hidden: initialSailing?.is_hidden ?? false,
            notify_guests: false,
            sort_order: initialSailing?.sort_order ?? 0,
        },
        validate: {
            departure_pier_id: value => value ? null : t`Required`,
            departs_at: value => value ? null : t`Enter a departure time`,
            arrives_at: (value, values) => value && value < values.departs_at ? t`Arrival must not be before departure` : null,
            capacity: value => Number.isInteger(Number(value)) && Number(value) >= 1 && Number(value) <= 500 ? null : t`Capacity must be between 1 and 500`,
            staff_hold: (value, values) => Number.isInteger(Number(value)) && Number(value) >= 0 && Number(value) <= Number(values.capacity) ? null : t`Staff hold must be between 0 and capacity`,
            min_passengers: (value, values) => value == null || (Number.isInteger(Number(value)) && Number(value) >= 0 && Number(value) <= Number(values.capacity)) ? null : t`Minimum passengers must be between 0 and capacity`,
            confirmation_deadline_at: (value, values) => Number(values.min_passengers) > 0 && !value ? t`Enter a confirmation deadline` : null,
            refund_window_hours: value => value == null || (Number.isInteger(Number(value)) && Number(value) >= 1 && Number(value) <= 720) ? null : t`Refund window must be between 1 and 720 hours`,
            change_cutoff_hours: value => value == null || String(value).trim() === "" || (Number.isInteger(Number(value)) && Number(value) >= 0 && Number(value) <= 720) ? null : t`Change cutoff must be between 0 and 720 hours`,
            price: value => !canEditPrice || (String(value).trim() !== "" && Number(value) >= 0) ? null : t`Enter a valid price`,
            sort_order: value => Number.isInteger(Number(value)) && Number(value) >= 0 ? null : t`Enter a valid sort order`,
        },
    });
    const timeInZone = (value: string) => dayjs.tz(value, timezone).format();
    const booked = sailing?.booked_count ?? 0;
    const waitlistHold = sailing?.waitlist_hold ?? 0;
    const committedSeats = booked + waitlistHold;
    const bookable = String(form.values.capacity).trim() === "" || String(form.values.staff_hold).trim() === ""
        ? null : Number(form.values.capacity) - Number(form.values.staff_hold);
    const overbooked = bookable !== null && bookable < committedSeats;
    const over = bookable === null ? 0 : committedSeats - bookable;

    return (
        <Modal opened onClose={onClose} heading={sailing ? t`Edit Sailing` : t`Add Sailing`} size="lg">
            <form onSubmit={form.onSubmit(async values => {
                if (overbooked) return;
                try {
                    const {price, ...otherValues} = values;
                    await actions.saveSailing.mutateAsync({
                        id: sailing?.id,
                        sailing: {
                            ...otherValues,
                            departure_pier_id: Number(values.departure_pier_id),
                            departs_at: timeInZone(values.departs_at),
                            arrives_at: values.arrives_at ? timeInZone(values.arrives_at) : null,
                            arrival_label: values.arrival_label.trim() || null,
                            boat_name: values.boat_name.trim() || null,
                            description: values.description.trim() || null,
                            capacity: Number(values.capacity),
                            staff_hold: Number(values.staff_hold),
                            min_passengers: values.min_passengers == null || Number(values.min_passengers) === 0 ? null : Number(values.min_passengers),
                            confirmation_deadline_at: values.confirmation_deadline_at ? timeInZone(values.confirmation_deadline_at) : null,
                            include_processing_fee_on_refund: values.include_processing_fee_on_refund,
                            refund_window_hours: values.refund_window_hours == null ? null : Number(values.refund_window_hours),
                            change_cutoff_hours: values.change_cutoff_hours == null || String(values.change_cutoff_hours).trim() === "" ? null : Number(values.change_cutoff_hours),
                            ...(canEditPrice ? {price: Number(price)} : {}),
                            sort_order: Number(values.sort_order),
                        },
                    });
                    showSuccess(sailing ? t`Sailing updated` : t`Sailing added`);
                    onClose();
                } catch (error) {
                    handleError(form, error);
                }
            })}>
                <Select label={t`Direction`} required allowDeselect={false}
                    data={[{value: "OUTBOUND", label: t`Getting there`}, {value: "RETURN", label: t`Getting back`}]}
                    {...form.getInputProps("direction")}/>
                <Select label={form.values.direction === "OUTBOUND" ? t`Departure pier` : t`Arrival pier`} required searchable data={piers.map(pier => ({value: String(pier.id), label: pier.name}))} {...form.getInputProps("departure_pier_id")}/>
                <TextInput type="datetime-local" label={t`Departure time`} description={timezone} required {...form.getInputProps("departs_at")}/>
                <TextInput type="datetime-local" label={t`Arrival time`} description={timezone} {...form.getInputProps("arrives_at")}/>
                <TextInput label={form.values.direction === "OUTBOUND" ? t`Arriving at` : t`Departing from`} {...form.getInputProps("arrival_label")}/>
                <TextInput label={t`Boat name`} {...form.getInputProps("boat_name")}/>
                <NumberInput label={t`Capacity`} required min={1} max={500} allowDecimal={false} {...form.getInputProps("capacity")}/>
                <NumberInput label={t`Staff hold`} required min={0} max={Number(form.values.capacity)} allowDecimal={false} {...form.getInputProps("staff_hold")}/>
                <NumberInput label={t`Change cutoff override in hours`} description={t`Buyers cannot move onto this sailing within this many hours of departure. Leave blank to use the event default.`} min={0} max={720} allowDecimal={false} {...form.getInputProps("change_cutoff_hours")}/>
                <Checkbox label={t`Lock manifest for buyer changes`} description={t`Buyers cannot move onto this sailing. They can only move off it to a later sailing once its change cutoff has passed.`} {...form.getInputProps("manifest_locked", {type: "checkbox"})}/>
                <NumberInput label={t`Minimum paid passengers`} description={t`0 = confirmed sailing (no minimum)`} min={0} max={Number(form.values.capacity)} allowDecimal={false} {...form.getInputProps("min_passengers")}/>
                {Number(form.values.min_passengers) > 0 && <>
                    <TextInput type="datetime-local" label={t`Decision deadline`} description={timezone} required {...form.getInputProps("confirmation_deadline_at")}/>
                    <Checkbox label={t`Include processing fee in refunds if this sailing is cancelled`} {...form.getInputProps("include_processing_fee_on_refund", {type: "checkbox"})}/>
                    <NumberInput label={t`Refund request window override in hours`} min={1} max={720} allowDecimal={false} {...form.getInputProps("refund_window_hours")}/>
                </>}
                {sailing && <Text size="sm">{t`Booked`}: {booked} · {t`Bookable capacity`}: {bookable ?? "–"}</Text>}
                {overbooked && <Alert color="red" role="alert">{t`Overbooked by ${over} seat(s): ${committedSeats} booked or waitlist-held, only ${bookable} bookable.`}</Alert>}
                <Textarea label={t`Description`} {...form.getInputProps("description")}/>
                {canEditPrice && <NumberInput label={t`Price`} required min={0} decimalScale={2} {...form.getInputProps("price")}/>}
                <NumberInput label={t`Sort order`} min={0} allowDecimal={false} {...form.getInputProps("sort_order")}/>
                <Checkbox label={t`Hidden`} {...form.getInputProps("is_hidden", {type: "checkbox"})}/>
                {sailing && <Checkbox label={t`Notify booked guests`} {...form.getInputProps("notify_guests", {type: "checkbox"})}/>}
                <ModalFooter>
                    <Button variant="default" onClick={onClose}>{t`Cancel`}</Button>
                    <Button type="submit" disabled={overbooked} loading={actions.saveSailing.isPending}>{t`Save`}</Button>
                </ModalFooter>
            </form>
        </Modal>
    );
}

function CopyModal({eventId, actions, onClose}: {eventId: string | undefined; actions: FerryActions; onClose: () => void}) {
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState("");
    const [sourceId, setSourceId] = useState<string | null>(null);
    const [daysShift, setDaysShift] = useState<number | string>(0);
    const {data, isLoading, isError} = useGetEvents({pageNumber: page, perPage: 50, query: search});
    const options = (data?.data ?? []).filter(event => event.id != null && String(event.id) !== eventId)
        .map(event => ({value: String(event.id), label: event.title}));

    return (
        <Modal opened onClose={onClose} heading={t`Copy Ferry Schedule`} size="md">
            <form onSubmit={async event => {
                event.preventDefault();
                if (!sourceId || daysShift === "" || !Number.isInteger(Number(daysShift))) return;
                try {
                    await actions.copy.mutateAsync({sourceEventId: Number(sourceId), daysShift: Number(daysShift)});
                    showSuccess(t`Ferry schedule copied`);
                    onClose();
                } catch {
                    showError(t`Could not copy the ferry schedule. Please try again.`);
                }
            }}>
                <Text size="sm">{t`Piers and sailings will be added to this event.`}</Text>
                {isError && <Alert color="red">{t`Could not load events. Please try again.`}</Alert>}
                <TextInput label={t`Search events`} value={search} onChange={event => {setSearch(event.currentTarget.value); setPage(1); setSourceId(null);}}/>
                <Select label={t`Source event`} placeholder={isLoading ? t`Loading...` : t`Select an event`}
                    data={options} value={sourceId} onChange={setSourceId} searchable required disabled={isLoading || isError}/>
                <Group>
                    <Button type="button" variant="subtle" disabled={page <= 1} onClick={() => {setPage(page - 1); setSourceId(null);}}>{t`Previous`}</Button>
                    <Button type="button" variant="subtle" disabled={!data?.meta?.last_page || page >= Number(data.meta.last_page)} onClick={() => {setPage(page + 1); setSourceId(null);}}>{t`Next`}</Button>
                </Group>
                <NumberInput label={t`Shift dates by days`} value={daysShift} onChange={setDaysShift} allowDecimal={false} required/>
                <ModalFooter>
                    <Button variant="default" onClick={onClose}>{t`Cancel`}</Button>
                    <Button type="submit" disabled={!sourceId || daysShift === ""} loading={actions.copy.isPending}>{t`Copy`}</Button>
                </ModalFooter>
            </form>
        </Modal>
    );
}

function FerryContent() {
    const {eventId} = useParams();
    const {data: event} = useGetEvent(eventId);
    const {can} = useAccess();
    const timezone = event?.timezone || "UTC";
    const actions = useFerry(eventId);
    const [pierModal, setPierModal] = useState<FerryPier | "new" | null>(null);
    const [sailingModal, setSailingModal] = useState<{sailing: FerrySailing | null; duplicate?: FerrySailing; direction: FerryDirection} | null>(null);
    const [copyOpen, setCopyOpen] = useState(false);
    const [bookingsSailing, setBookingsSailing] = useState<FerrySailing | null>(null);
    const [waitlistSailing, setWaitlistSailing] = useState<FerrySailing | null>(null);
    const [refundWindowValue, setRefundWindowValue] = useState<number | string>("");
    const [changeCutoffValue, setChangeCutoffValue] = useState<number | string | null>(null);
    const displayedChangeCutoff = changeCutoffValue ?? actions.refundWindow.data?.ferry_change_cutoff_hours ?? 2;
    const validChangeCutoff = String(displayedChangeCutoff).trim() !== ""
        && Number.isInteger(Number(displayedChangeCutoff))
        && Number(displayedChangeCutoff) >= 0
        && Number(displayedChangeCutoff) <= 720;
    const piers = [...(actions.piers.data ?? [])].sort((a, b) => a.sort_order - b.sort_order);
    const pierById = new Map(piers.map(pier => [pier.id, pier]));

    const movePier = async (index: number, step: number) => {
        const ids = piers.map(pier => pier.id);
        const target = index + step;
        if (target < 0 || target >= ids.length) return;
        [ids[index], ids[target]] = [ids[target], ids[index]];
        try {
            await actions.reorderPiers.mutateAsync(ids);
        } catch {
            showError(t`Could not reorder piers. Please try again.`);
        }

    };

    return (
        <PageBody>
            <PageTitle>{t`Ferries`}</PageTitle>
            {(actions.piers.isError || actions.sailings.isError || actions.refundWindow.isError) && <Alert color="red">{t`Could not load ferry information. Please try again.`}</Alert>}
            <Stack gap="xl">
                <Group align="end">
                    <NumberInput label={t`Default refund request window in hours`} min={1} max={720} allowDecimal={false}
                        value={refundWindowValue === "" ? actions.refundWindow.data?.refund_window_hours ?? 72 : refundWindowValue}
                        onChange={setRefundWindowValue}/>
                    <WriteAccess><Button loading={actions.saveRefundWindow.isPending} onClick={() => {
                        const hours = Number(refundWindowValue === "" ? actions.refundWindow.data?.refund_window_hours ?? 72 : refundWindowValue);
                        if (!Number.isInteger(hours) || hours < 1 || hours > 720) return;
                        actions.saveRefundWindow.mutate(hours, {
                            onSuccess: () => {setRefundWindowValue(""); showSuccess(t`Refund window saved`);},
                            onError: () => showError(t`Could not save the refund window.`),
                        });
                    }}>{t`Save refund window`}</Button></WriteAccess>
                </Group>
                <Group align="end">
                    <NumberInput label={t`Default change cutoff in hours`} description={t`Buyers cannot move onto a sailing within this many hours of departure, unless overridden.`} min={0} max={720} allowDecimal={false}
                        disabled={!actions.refundWindow.isSuccess || actions.saveChangeCutoff.isPending}
                        value={displayedChangeCutoff}
                        onChange={setChangeCutoffValue}/>
                    <WriteAccess><Button disabled={!actions.refundWindow.isSuccess || !validChangeCutoff} loading={actions.saveChangeCutoff.isPending} onClick={() => {
                        const hours = Number(displayedChangeCutoff);
                        actions.saveChangeCutoff.mutate(hours, {
                            onSuccess: () => {setChangeCutoffValue(null); showSuccess(t`Change cutoff saved`);},
                            onError: () => showError(t`Could not save the change cutoff.`),
                        });
                    }}>{t`Save change cutoff`}</Button></WriteAccess>
                </Group>
                <Group justify="space-between">
                    <Title order={2}>{t`Piers`}</Title>
                    <Group>
                        <WriteAccess><Button variant="default" onClick={() => setCopyOpen(true)}>{t`Copy from event`}</Button></WriteAccess>
                        <CreateButton onClick={() => setPierModal("new")}>{t`Add Pier`}</CreateButton>
                    </Group>
                </Group>
                {actions.piers.isLoading ? <Text>{t`Loading...`}</Text> : actions.piers.isSuccess && (
                    piers.length === 0 ? <Text>{t`No piers yet.`}</Text> :
                    <Table><Table.Tbody>{piers.map((pier, index) => (
                        <Table.Tr key={pier.id}>
                            <Table.Td><Text component="span" c={pier.colour}>{symbols[pier.symbol]}</Text> {pier.name} {pier.is_tbc && <Badge>{t`TBC`}</Badge>}{pier.short_description && <Text size="sm">{pier.short_description}</Text>}</Table.Td>
                            <Table.Td><WriteAccess><Group justify="flex-end" gap="xs">
                                <ActionIcon variant="subtle" aria-label={t`Move pier up`} disabled={index === 0 || actions.reorderPiers.isPending} onClick={() => movePier(index, -1)}><IconArrowUp size={18}/></ActionIcon>
                                <ActionIcon variant="subtle" aria-label={t`Move pier down`} disabled={index === piers.length - 1 || actions.reorderPiers.isPending} onClick={() => movePier(index, 1)}><IconArrowDown size={18}/></ActionIcon>
                                <ActionIcon variant="subtle" aria-label={t`Edit pier`} onClick={() => setPierModal(pier)}><IconPencil size={18}/></ActionIcon>
                                <ActionIcon variant="subtle" color="red" aria-label={t`Delete pier`} onClick={() => confirmationDialog(t`Delete this pier?`, () => {
                                    actions.deletePier.mutate(pier.id, {onError: () => showError(t`Could not delete the pier. Piers in use cannot be deleted.`)});
                                }, {destructive: true})}><IconTrash size={18}/></ActionIcon>
                            </Group></WriteAccess></Table.Td>
                        </Table.Tr>
                    ))}</Table.Tbody></Table>
                )}
                {(["OUTBOUND", "RETURN"] as FerryDirection[]).map(direction => {
                    const sailings = (actions.sailings.data ?? []).filter(sailing => sailing.direction === direction)
                        .sort((a, b) => Date.parse(a.departs_at) - Date.parse(b.departs_at));
                    return <Stack key={direction}>
                        <Group justify="space-between">
                            <Title order={2}>{direction === "OUTBOUND" ? t`Getting there` : t`Getting back`}</Title>
                            <CreateButton disabled={!piers.length || !event} onClick={() => setSailingModal({sailing: null, direction})}>{t`Add Sailing`}</CreateButton>
                        </Group>
                        {actions.sailings.isLoading ? <Text>{t`Loading...`}</Text> : actions.sailings.isSuccess && (
                            sailings.length === 0 ? <Text>{t`No sailings yet.`}</Text> :
                            <Table><Table.Tbody>{sailings.map(sailing => {
                                const pier = pierById.get(sailing.departure_pier_id);
                                const guests = sailing.booked_count;
                                const staff = sailing.staff_hold;
                                const capacity = sailing.capacity;
                                return <Table.Tr key={sailing.id}>
                                    <Table.Td>
                                        {sailing.direction === "RETURN" && sailing.arrival_label && <Text size="sm">{t`Departing from`}: {sailing.arrival_label}</Text>}
                                        {sailing.direction === "OUTBOUND" ? t`Departing from` : t`Arriving at`}: {pier ? <><Text component="span" c={pier.colour}>{symbols[pier.symbol]}</Text> {pier.name} {pier.is_tbc && <Badge>{t`TBC`}</Badge>}</> : t`Unknown pier`}
                                        {sailing.direction === "OUTBOUND" && sailing.arrival_label && <Text size="sm">{t`Arriving at`}: {sailing.arrival_label}</Text>}
                                        <Text size="sm">{prettyDate(sailing.departs_at, timezone)}{sailing.arrives_at ? ` – ${prettyDate(sailing.arrives_at, timezone)}` : ""}</Text>
                                        {sailing.boat_name && <Text size="sm">{sailing.boat_name}</Text>}
                                    </Table.Td>
                                    <Table.Td>
                                        <Text size="sm">{t`Booked`}: {guests} · {t`Waitlist hold`}: {sailing.waitlist_hold} · {t`Staff hold`}: {staff} · {t`Capacity`}: {capacity}</Text>
                                        <Text size="sm">{t`Waitlist entries`}: {sailing.waitlist_count}</Text>
                                        {sailing.min_passengers != null && <Text size="sm">
                                            {t`${sailing.paid_opt_in_count} / ${sailing.min_passengers} paid opt-ins`} · {sailing.confirmation_status}
                                            {sailing.confirmation_deadline_at && ` · ${prettyDate(sailing.confirmation_deadline_at, timezone)}`}
                                        </Text>}
                                        <Text size="sm">{t`Bookable capacity`}: {sailing.bookable_capacity} · {t`Available`}: {sailing.remaining_seats}</Text>
                                        {guests + sailing.waitlist_hold > sailing.bookable_capacity ? <Badge color="red">{t`Overbooked`}</Badge> : <Progress.Root size="lg" aria-label={t`Sailing occupancy`}>
                                            <Progress.Section value={capacity > 0 ? Math.min(staff / capacity * 100, 100) : 0} color="orange"/>
                                            <Progress.Section value={capacity > 0 ? Math.min(guests / capacity * 100, Math.max(0, 100 - staff / capacity * 100)) : 0} color="blue"/>
                                            <Progress.Section value={capacity > 0 ? Math.min(sailing.waitlist_hold / capacity * 100, Math.max(0, 100 - (staff + guests) / capacity * 100)) : 0} color="violet"/>
                                        </Progress.Root>}
                                    </Table.Td>
                                    <Table.Td>{can("VIEW_FINANCIALS") && sailing.price != null && (Number(sailing.price) === 0 ? t`Included` : `${event?.currency ?? ""} ${Number(sailing.price).toFixed(2)}`)} {sailing.is_hidden && <Badge>{t`Hidden`}</Badge>} {sailing.manifest_locked && <Badge>{t`Manifest locked`}</Badge>}</Table.Td>
                                    <Table.Td><Group justify="flex-end" gap="xs">
                                        <Button variant="subtle" onClick={() => setBookingsSailing(sailing)}>{t`Ferry bookings`}</Button>
                                        <Button variant="subtle" onClick={() => setWaitlistSailing(sailing)}>{t`Waitlist`} ({sailing.waitlist_count})</Button>
                                        <WriteAccess>
                                        {sailing.confirmation_status === "PROVISIONAL" && <>
                                            <Button variant="light" onClick={() => confirmationDialog(t`Confirm this sailing even if it is below the minimum?`, () => {
                                                actions.confirmSailing.mutate(sailing.id, {onSuccess: () => showSuccess(t`Sailing confirmed`), onError: () => showError(t`Could not confirm the sailing.`)});
                                            })}>{t`Confirm anyway`}</Button>
                                            <Button variant="light" color="red" onClick={() => confirmationDialog(t`Cancel this provisional sailing now?`, () => {
                                                actions.cancelSailing.mutate(sailing.id, {onSuccess: () => showSuccess(t`Sailing cancelled`), onError: () => showError(t`Could not cancel the sailing.`)});
                                            }, {destructive: true})}>{t`Cancel sailing now`}</Button>
                                        </>}
                                        <ActionIcon variant="subtle" aria-label={t`Edit sailing`} onClick={() => setSailingModal({sailing, direction})}><IconPencil size={18}/></ActionIcon>
                                        <ActionIcon variant="subtle" aria-label={t`Duplicate sailing`} onClick={() => setSailingModal({sailing: null, duplicate: sailing, direction})}><IconCopy size={18}/></ActionIcon>
                                        <ActionIcon variant="subtle" color="red" aria-label={t`Delete sailing`} onClick={() => confirmationDialog(t`Delete this sailing?`, () => {
                                            actions.deleteSailing.mutate(sailing.id, {onError: () => showError(t`Could not delete the sailing.`)});
                                        }, {destructive: true})}><IconTrash size={18}/></ActionIcon>
                                        </WriteAccess>
                                    </Group></Table.Td>
                                </Table.Tr>;
                            })}</Table.Tbody></Table>
                        )}
                    </Stack>;
                })}
            </Stack>
            {pierModal && <PierModal pier={pierModal === "new" ? null : pierModal} actions={actions} onClose={() => setPierModal(null)}/>}
            {sailingModal && <SailingModal {...sailingModal} piers={piers} timezone={timezone} actions={actions} onClose={() => setSailingModal(null)}/>}
            {copyOpen && <CopyModal eventId={eventId} actions={actions} onClose={() => setCopyOpen(false)}/>}
            {bookingsSailing && <BookingsModal eventId={eventId} sailing={bookingsSailing} sailings={actions.sailings.data ?? []} piers={piers} timezone={timezone} onClose={() => setBookingsSailing(null)}/>}
            {waitlistSailing && <WaitlistModal eventId={eventId} sailing={waitlistSailing} onClose={() => setWaitlistSailing(null)}/>}
        </PageBody>
    );
}

export default function Ferry() {
    return <RequirePermission permission="EDIT"><FerryContent/></RequirePermission>;
}
