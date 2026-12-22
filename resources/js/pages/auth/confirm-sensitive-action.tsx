import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { IdentityConfirmationDialog } from '@/components/identity-confirmation-prompt';
import { Button } from '@/components/ui/button';
import type { IdentityChallenge } from '@/lib/identity-confirmation';

/** Handles direct browser visits to protected downloads. */
export default function ConfirmSensitiveAction({
    challenge,
}: {
    challenge: IdentityChallenge;
}) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(true);

    return (
        <>
            <Head title={t('stepUp.title')} />
            <Button asChild variant="outline">
                <a href="/dashboard">{t('common.cancel')}</a>
            </Button>
            {isOpen ? (
                <IdentityConfirmationDialog
                    prompt={{
                        challenge,
                        resume: () => window.location.reload(),
                    }}
                    onClose={() => setIsOpen(false)}
                />
            ) : null}
        </>
    );
}
