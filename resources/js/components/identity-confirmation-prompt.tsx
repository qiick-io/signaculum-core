import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StepUpDialog } from '@/components/step-up-dialog';
import {
    identityConfirmationTransport,
    identityPromptEvent,
    type IdentityPrompt,
} from '@/lib/identity-confirmation';

/** Presents one confirmation dialog while retaining the initiating browser action. */
export function IdentityConfirmationPrompt() {
    const [prompt, setPrompt] = useState<IdentityPrompt | null>(null);

    useEffect(() => {
        const open = (event: Event) => {
            setPrompt((event as CustomEvent<IdentityPrompt>).detail);
        };
        window.addEventListener(identityPromptEvent, open);

        return () => window.removeEventListener(identityPromptEvent, open);
    }, []);

    return prompt ? (
        <IdentityConfirmationDialog
            key={prompt.challenge.context}
            prompt={prompt}
            onClose={() => setPrompt(null)}
        />
    ) : null;
}

function IdentityConfirmationDialog({
    prompt,
    onClose,
}: {
    prompt: IdentityPrompt;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const transport = useMemo(
        () => identityConfirmationTransport(prompt.challenge),
        [prompt.challenge],
    );
    const descriptions: Record<string, string> = {
        'profile.destroy': t('settings.deleteAccount.warningDescription'),
        'organisations.destroy': t('organisations.danger.confirmDescription'),
        'admin.users.activation.update': t(
            'admin.users.confirm.deactivateDescription',
        ),
    };

    return (
        <StepUpDialog
            open
            description={
                descriptions[prompt.challenge.purpose ?? ''] ??
                t('stepUp.description')
            }
            typedName={prompt.challenge.typedName ?? undefined}
            transport={transport}
            recoveryHref="/settings/security"
            returnFocusTargetSelector={
                prompt.challenge.purpose === 'organisations.destroy'
                    ? '[data-test="organisation-delete"]'
                    : undefined
            }
            onCancel={() => {
                prompt.cancel?.();
                onClose();
            }}
            onConfirmed={({ proof }) => {
                onClose();
                prompt.resume(proof);
            }}
        />
    );
}
