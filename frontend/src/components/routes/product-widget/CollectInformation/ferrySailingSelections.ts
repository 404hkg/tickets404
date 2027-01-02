import type {CheckoutRequirements, FerryDirection} from "../../../../api/order.client.ts";

export type FerrySelections = Record<number, Partial<Record<FerryDirection, number>>>;
export type FerryBackupSelection = number | "REFUND";
export type FerryBackupSelections = Record<number, Partial<Record<FerryDirection, FerryBackupSelection>>>;
export type FerryWaitlistSelections = Record<number, Partial<Record<FerryDirection, {
    sailing_id: number;
    preference: 'ANY_SINGLE_SEAT' | 'WHOLE_GROUP';
}>>>;

const directions: FerryDirection[] = ['OUTBOUND', 'RETURN'];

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
        const backupSelection = backups[index]?.[direction];
        const backup = typeof backupSelection === "number"
            ? sailings.find(item => item.id === backupSelection)
            : undefined;
        const backupCount = indices.filter(i => backups[i]?.[direction] === backup?.id).length;
        return !!sailing && selectedCount <= sailing.remaining_seats
            && (!sailing.is_provisional || backupSelection === "REFUND"
                || (!!backup && backup.confirmation_status === "CONFIRMED"
                    && backupCount <= backup.remaining_seats));
    });
});

export const missingPendingBackupChoices = (
    requirements: CheckoutRequirements,
    indices: number[],
    selections: FerrySelections,
    backups: FerryBackupSelections,
) => directions.flatMap(direction => indices.flatMap(index => {
    const sailing = requirements.sailings[direction].find(item => item.id === selections[index]?.[direction]);
    if (!sailing?.is_provisional) return [];

    const backupSelection = backups[index]?.[direction];
    const backup = typeof backupSelection === "number"
        ? requirements.sailings[direction].find(item => item.id === backupSelection)
        : undefined;

    return backupSelection === "REFUND" || backup?.confirmation_status === "CONFIRMED"
        ? []
        : [{index, direction, sailingId: sailing.id}];
}));

export const getSailingIndices = (
    indices: number[],
    selections: FerrySelections,
    direction: FerryDirection,
    sailingId: number,
) => indices.filter(index => selections[index]?.[direction] === sailingId);

export const getAssignedCount = (
    requirements: CheckoutRequirements,
    indices: number[],
    selections: FerrySelections,
    direction: FerryDirection,
) => indices.filter(index => requirements.sailings[direction]
    .some(sailing => sailing.id === selections[index]?.[direction])).length;

export const setSailingCount = (
    requirements: CheckoutRequirements,
    indices: number[],
    selections: FerrySelections,
    backups: FerryBackupSelections,
    direction: FerryDirection,
    sailingId: number,
    count: number,
) => {
    const sailings = requirements.sailings[direction];
    const assigned = getSailingIndices(indices, selections, direction, sailingId);
    const unassigned = indices.filter(index => !sailings.some(sailing => sailing.id === selections[index]?.[direction]));
    const removed = assigned.slice(Math.max(count, 0));
    const added = unassigned.slice(0, Math.max(count - assigned.length, 0));
    const nextSelections = {...selections};
    const nextBackups = {...backups};
    const sharedBackup = assigned.length ? backups[assigned[0]]?.[direction] : undefined;

    [...removed, ...added].forEach(index => {
        nextSelections[index] = {...nextSelections[index]};
        nextBackups[index] = {...nextBackups[index]};
        delete nextSelections[index][direction];
        delete nextBackups[index][direction];
    });
    added.forEach(index => {
        nextSelections[index][direction] = sailingId;
        if (sharedBackup !== undefined) nextBackups[index][direction] = sharedBackup;
    });

    return {selections: nextSelections, backups: nextBackups};
};
