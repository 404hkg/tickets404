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
        <div className={classes.title}>{t`How paying later works`}</div>
        <ol className={classes.steps} data-testid="pay-later-steps">
            <li>{t`Place your order. Your places are held and your tickets are issued, marked as unpaid.`}</li>
            <li>
                {isPayer
                    ? t`You'll see how to pay and the amount due on the next screen.`
                    : t`You'll see how to pay and the amount due on the next screen, and we'll email them to you.`}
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
