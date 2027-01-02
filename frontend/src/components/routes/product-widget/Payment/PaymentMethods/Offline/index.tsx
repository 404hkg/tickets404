import {t} from "@lingui/macro";
import {Card} from "../../../../../common/Card";
import classes from "./OfflinePaymentMethod.module.scss";
import {dateToBrowserTz} from "../../../../../../utilites/dates.ts";

export const OfflinePaymentMethod = ({
    holdHours,
    paymentDueAt,
    timezone,
}: {
    holdHours: number;
    paymentDueAt?: string | null;
    timezone: string;
}) => (
    <Card>
        <div className={classes.title}>{t`How offline payment works`}</div>
        <ol className={classes.steps} data-testid="pay-later-steps">
            <li>{t`Click Place order.`}</li>
            <li>{t`Payment instructions appear on the next screen.`}</li>
            <li>{t`Upload proof of payment.`}</li>
            <li>{t`Wait for confirmation from the organizer. You will be notified by email.`}</li>
        </ol>
        <p>
            {paymentDueAt
                ? t`Please complete payment by ${dateToBrowserTz(paymentDueAt, timezone)}.`
                : t`Payment is due within ${holdHours} hours after placing your order. The ticket sale deadline may be earlier.`}
        </p>
        <p>{t`Note: Your ticket is not valid until the organizer confirms your payment. Your tickets and ferry seats will be released automatically if payment is not received in time.`}</p>
    </Card>
);
