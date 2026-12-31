import {t} from "@lingui/macro";
import {Card} from "../../../../../common/Card";
import classes from "./OfflinePaymentMethod.module.scss";
import {dateToBrowserTz} from "../../../../../../utilites/dates.ts";
import {Anchor, Text} from "@mantine/core";
import {UserGeneratedContent} from "../../../../../common/UserGeneratedContent";
import {EventSettings} from "../../../../../../types.ts";

export const OfflinePaymentMethod = ({
    isPayer,
    holdHours,
    paymentDueAt,
    timezone,
    settings,
}: {
    isPayer: boolean;
    holdHours: number;
    paymentDueAt?: string | null;
    timezone: string;
    settings?: EventSettings;
}) => (
    <Card>
        <div className={classes.title}>{t`How PayMe / FPS / Bank transfer works`}</div>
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
        {settings?.offline_payment_instructions && <UserGeneratedContent html={settings.offline_payment_instructions}/>}
        {settings?.fps_proxy_value && <Text mt="sm">{t`FPS proxy`}: {settings.fps_proxy_value}</Text>}
        {settings?.fps_payee_name && <Text mt="sm">{settings.fps_payee_name}</Text>}
        {(settings?.payme_display_name || settings?.payme_qr_image_url || settings?.payme_instructions || settings?.payme_paylink_url) && (
            <div>
                <Text fw={600} mt="sm">{settings.payme_display_name || t`Pay with PayMe`}</Text>
                {settings.payme_qr_image_url && (
                    <img src={settings.payme_qr_image_url} alt={t`PayMe QR code`} style={{maxWidth: 220}}/>
                )}
                {settings.payme_instructions && <Text>{settings.payme_instructions}</Text>}
                {settings.payme_paylink_url && (
                    <Anchor href={settings.payme_paylink_url} target="_blank" rel="noopener noreferrer">{t`Open PayMe`}</Anchor>
                )}
            </div>
        )}
        {settings?.offline_payment_help_note && <Text mt="sm">{settings.offline_payment_help_note}</Text>}
    </Card>
);
