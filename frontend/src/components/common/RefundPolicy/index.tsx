import {t} from "@lingui/macro";
import {Checkbox, Text} from "@mantine/core";
import {Card} from "../Card";

export const RefundPolicy = ({policy, required, acknowledged, onChange}: {
    policy: string | null | undefined;
    required: boolean;
    acknowledged: boolean;
    onChange: (acknowledged: boolean) => void;
}) => {
    if (!policy?.trim()) return null;

    return (
        <Card>
            <Text fw={700}>{t`Refund policy`}</Text>
            <Text style={{whiteSpace: 'pre-wrap'}}>{policy}</Text>
            <Checkbox
                mt="md"
                label={t`I acknowledge the refund policy`}
                required={required}
                checked={acknowledged}
                onChange={event => onChange(event.currentTarget.checked)}
            />
        </Card>
    );
};
