import { router } from '@inertiajs/react';
import { Passkeys, UserCancelledError } from '@laravel/passkeys';
import { usePasskeyRegister } from '@laravel/passkeys/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import { ManagePasskeys as ManagePasskeysSection } from '@/components/auth/manage-passkeys';
import type { ManagePasskeysItem } from '@/components/auth/manage-passkeys';
import { Separator } from '@/components/ui/separator';
import { identityProof } from '@/lib/identity-confirmation';
import { registrationOptions } from '@/routes/passkey';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

/**
 * Wires Fortify passkey registration and deletion into `@qiick/manage-passkeys`.
 * Keeps the `passkeys` scroll target id used by Signaculum settings deep links.
 */
export default function ManagePasskeys({
    canManagePasskeys = false,
    passkeys = [],
}: Props) {
    const { t } = useTranslation();
    const [deletingPasskeyId, setDeletingPasskeyId] = useState<number | null>(
        null,
    );
    const [hasConfirmationError, setHasConfirmationError] = useState(false);

    const {
        register: registerPasskey,
        isLoading: registeringPasskey,
        error: registerPasskeyError,
        errorInstance: registerPasskeyErrorInstance,
        isSupported: passkeysSupported,
    } = usePasskeyRegister({
        onSuccess: () => {
            router.reload({ only: ['passkeys'] });
        },
    });

    const registerErrorMessage =
        registerPasskeyErrorInstance instanceof UserCancelledError
            ? null
            : registerPasskeyError;

    if (!canManagePasskeys) {
        return null;
    }

    const unsupportedReason =
        typeof window !== 'undefined' && !window.isSecureContext
            ? 'https'
            : 'browser';

    return (
        <>
            <Separator />

            <ManagePasskeysSection
                sectionId="passkeys"
                passkeys={passkeys.map((passkey): ManagePasskeysItem => ({
                    id: passkey.id,
                    name: passkey.name,
                    createdAtDiff: passkey.created_at_diff,
                    lastUsedAtDiff: passkey.last_used_at_diff,
                    authenticator: passkey.authenticator,
                }))}
                isSupported={passkeysSupported}
                isRegistering={registeringPasskey}
                registerErrorMessage={
                    hasConfirmationError
                        ? t('stepUp.invalid')
                        : registerErrorMessage
                }
                deletingPasskeyId={deletingPasskeyId}
                unsupportedReason={unsupportedReason}
                onRegister={async (name) => {
                    setHasConfirmationError(false);
                    try {
                        const response = await fetch(
                            registrationOptions.url(),
                            {
                                headers: {
                                    Accept: 'application/json',
                                    'X-Step-Up-Preflight': '1',
                                },
                            },
                        );
                        if (response.status === 204) {
                            await registerPasskey(name);
                            return;
                        }

                        const proof = await identityProof(response);

                        if (!proof) {
                            return;
                        }

                        Passkeys.configure({
                            fetch: { headers: { 'X-Step-Up-Proof': proof } },
                        });
                        await registerPasskey(name);
                    } catch {
                        setHasConfirmationError(true);
                    } finally {
                        Passkeys.configure({ fetch: { headers: {} } });
                    }
                }}
                onDelete={(passkeyId) => {
                    setDeletingPasskeyId(passkeyId);
                    router.delete(destroy.url(passkeyId), {
                        preserveScroll: true,
                        onFinish: () => {
                            setDeletingPasskeyId(null);
                        },
                    });
                }}
            />
        </>
    );
}
