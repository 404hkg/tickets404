import {t} from "@lingui/macro";
import {Card} from "../../../../../common/Card";
import classes from "./OfflinePaymentMethod.module.scss";
import {dateToBrowserTz} from "../../../../../../utilites/dates.ts";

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
        <ol className={classes.steps} data-testid="pay-later-steps">
            <li>
                <strong>{t`Place your order to reserve your tickets and ferry seats — don't pay yet.`}</strong>
            </li>
            <li>
                {isPayer
                    ? t`Payment details appear on the next screen.`
                    : t`Payment details appear on the next screen and are emailed to you.`}
            </li>
            <li>{t`The organizer confirms your order when payment arrives.`}</li>
        </ol>
        <p>
            {paymentDueAt
                ? t`Please complete payment by ${dateToBrowserTz(paymentDueAt, timezone)}. Your tickets and ferry seats will be released automatically if payment is not received in time.`
                : t`Payment is due within ${holdHours} hours after placing your order. The ticket sale deadline may be earlier.`}
        </p>
    </Card>
);
