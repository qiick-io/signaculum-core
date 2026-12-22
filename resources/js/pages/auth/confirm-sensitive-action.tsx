import { Head } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StepUpForm } from '@/components/step-up-dialog';
import {
    identityConfirmationTransport,
    type IdentityChallenge,
} from '@/lib/identity-confirmation';

/** Handles direct browser visits to protected downloads. */
export default function ConfirmSensitiveAction({
    challenge,
}: {
    challenge: IdentityChallenge;
}) {
    const { t } = useTranslation();
    const [hasDownloadError, setHasDownloadError] = useState(false);
    const transport = useMemo(
        () => identityConfirmationTransport(challenge),
        [challenge],
    );

    async function download(proof?: string): Promise<void> {
        if (!proof) {
            window.location.reload();

            return;
        }

        try {
            const response = await fetch(window.location.href, {
                headers: {
                    Accept: 'application/json',
                    'X-Step-Up-Proof': proof,
                },
            });
            const disposition =
                response.headers.get('Content-Disposition') ?? '';
            if (!response.ok || !disposition.startsWith('attachment')) {
                setHasDownloadError(true);

                return;
            }

            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download =
                /filename="?([^";]+)"?/u.exec(disposition)?.[1] ?? '';
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch {
            setHasDownloadError(true);
        }
    }

    return (
        <>
            <Head title={t('stepUp.title')} />
            <h1 className="text-xl font-semibold">{t('stepUp.title')}</h1>
            {hasDownloadError ? (
                <p role="alert">{t('stepUp.invalid')}</p>
            ) : null}
            <StepUpForm
                transport={transport}
                typedName={challenge.typedName ?? undefined}
                recoveryHref="/settings/security"
                onCancel={() => window.location.assign('/dashboard')}
                onConfirmed={({ proof }) => void download(proof)}
            />
        </>
    );
}
