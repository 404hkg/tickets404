import {t} from "@lingui/macro";
import {Card} from "../../../../../common/Card";
import classes from "./OfflinePaymentMethod.module.scss";
import {dateToBrowserTz} from "../../../../../../utilites/dates.ts";
import {Alert} from "@mantine/core";

export const OfflinePaymentMethod = ({
    isPayer,
    holdHours,
    paymentDueAt,
    timezone,
}: {
    isPayer: boolean;
    holdHours: number;
    paymentDueAt?: string | null;
    timezone: string;
}) => (
    <Card>
        <div className={classes.title}>{t`How PayMe / FPS / Bank transfer works`}</div>
        <Alert color="orange" mb="md">
            {isPayer
                ? t`Click Place order first to reserve the tickets and ferry seats. Do not transfer money yet — the PayMe / FPS QR code, payment reference, and exact amount will appear immediately on the next screen.`
                : t`Click Place order first to reserve your tickets and ferry seats. Do not transfer money yet — your PayMe / FPS QR code, payment reference, and exact amount will appear immediately on the next screen (and be emailed to you).`}
        </Alert>
        <ol className={classes.steps} data-testid="pay-later-steps">
            <li>{t`Place your order. Your places are held and your tickets are issued, marked as unpaid.`}</li>
            <li>
                {isPayer
                    ? t`Payment instructions and the amount due appear immediately on the next screen after placing the order.`
                    : t`Payment instructions and the amount due appear immediately on the next screen after placing the order, and we'll email them to you.`}
            </li>
            <li>{t`The organizer confirms your order once your payment arrives.`}</li>
        </ol>
        <p>
            {paymentDueAt
                ? t`Please complete payment by ${dateToBrowserTz(paymentDueAt, timezone)}. Your tickets and ferry seats will be released automatically if payment is not received in time.`
                : t`Payment is due within ${holdHours} hours after placing your order. The ticket sale deadline may be earlier.`}
        </p>
    </Card>
);
