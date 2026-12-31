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
