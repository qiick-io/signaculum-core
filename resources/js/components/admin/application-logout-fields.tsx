import { useTranslation } from 'react-i18next';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { STRING_LIMITS } from '@/lib/string-limits';

type Props = {
    channel: 'frontchannel' | 'backchannel';
    uri: string;
    isSessionRequired: boolean;
    disabled: boolean;
    uriError?: string;
    sessionRequiredError?: string;
    onUriChange: (value: string) => void;
    onSessionRequiredChange: (value: boolean) => void;
};

export function ApplicationLogoutFields({
    channel,
    uri,
    isSessionRequired,
    disabled,
    uriError,
    sessionRequiredError,
    onUriChange,
    onSessionRequiredChange,
}: Props) {
    const { t } = useTranslation();
    const uriId = `application-${channel}-logout-uri`;
    const sessionId = `application-${channel}-session-required`;
    const descriptionId = `${uriId}-hint`;
    const errorId = `${uriId}-error`;
    const sessionHintId = `${sessionId}-hint`;

    return (
        <>
            <Field data-invalid={!!uriError || undefined}>
                <FieldLabel htmlFor={uriId}>
                    {t(`admin.applications.form.${channel}LogoutUri`)}
                </FieldLabel>
                <Input
                    id={uriId}
                    name={`${channel}_logout_uri`}
                    type="url"
                    autoCapitalize="none"
                    autoCorrect="off"
                    spellCheck={false}
                    value={uri}
                    maxLength={STRING_LIMITS.URL}
                    disabled={disabled}
                    aria-invalid={!!uriError || undefined}
                    aria-describedby={uriError ? `${descriptionId} ${errorId}` : descriptionId}
                    onChange={(event) => onUriChange(event.target.value)}
                />
                <FieldDescription id={descriptionId}>
                    {t(`admin.applications.form.${channel}LogoutUriHint`)}
                </FieldDescription>
                <FieldError id={errorId}>{uriError}</FieldError>
            </Field>

            <Field>
                <div className="flex items-start gap-3">
                    <Checkbox
                        id={sessionId}
                        name={`is_${channel}_logout_session_required`}
                        checked={isSessionRequired}
                        disabled={disabled}
                        aria-describedby={sessionHintId}
                        onCheckedChange={(checked) => onSessionRequiredChange(checked === true)}
                    />
                    <div className="grid gap-1.5 leading-none">
                        <FieldLabel htmlFor={sessionId}>
                            {t(`admin.applications.form.${channel}LogoutSessionRequired`)}
                        </FieldLabel>
                        <FieldDescription id={sessionHintId}>
                            {t(`admin.applications.form.${channel}LogoutSessionRequiredHint`)}
                        </FieldDescription>
                    </div>
                </div>
                <FieldError>{sessionRequiredError}</FieldError>
            </Field>
        </>
    );
}
