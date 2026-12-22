import { useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { identityProof } from '@/lib/identity-confirmation';
import { qrCode, recoveryCodes, secretKey } from '@/routes/two-factor';

export type TwoFactorSetupData = {
    qrCodeSvg: string;
    manualSetupKey: string;
};

type SetupLoadResult = 'loaded' | 'failed' | 'cancelled';

export const OTP_MAX_LENGTH = 6;

/** Holds setup credentials together in component state, outside Inertia's HTTP state. */
export const useTwoFactorAuth = () => {
    const { t } = useTranslation();
    const [setupData, setSetupData] = useState<TwoFactorSetupData | null>(null);
    const [recoveryCodesList, setRecoveryCodesList] = useState<string[]>([]);
    const [errors, setErrors] = useState<string[]>([]);

    const clearSetupData = useCallback((): void => {
        setSetupData(null);
    }, []);

    const clearTwoFactorAuthData = useCallback((): void => {
        clearSetupData();
        setErrors([]);
        setRecoveryCodesList([]);
    }, [clearSetupData]);

    const fetchRecoveryCodes = useCallback(async (): Promise<void> => {
        try {
            setErrors([]);
            const headers = { Accept: 'application/json' };
            const initial = await fetch(recoveryCodes.url(), { headers });
            let response = initial;

            if (initial.status === 423) {
                const proof = await identityProof(initial);
                if (!proof) {
                    return;
                }
                response = await fetch(recoveryCodes.url(), {
                    headers: { ...headers, 'X-Step-Up-Proof': proof },
                });
            }

            if (!response.ok) {
                throw new Error('Recovery codes could not be loaded.');
            }

            const codes = (await response.json()) as string[];
            setRecoveryCodesList(codes);
        } catch {
            setErrors([t('settings.twoFactor.recoveryCodes.loadFailed')]);
            setRecoveryCodesList([]);
        }
    }, [t]);

    const fetchSetupData = async (
        signal: AbortSignal,
    ): Promise<SetupLoadResult> => {
        const options = {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            signal,
        } as const;

        try {
            const qrResponse = await fetch(qrCode.url(), options);
            signal.throwIfAborted();

            if (!qrResponse.ok) {
                return 'failed';
            }

            const qrPayload = (await qrResponse.json()) as {
                svg?: string;
                url?: string;
            } | null;
            signal.throwIfAborted();

            if (
                typeof qrPayload?.svg !== 'string' ||
                !qrPayload.svg ||
                typeof qrPayload.url !== 'string'
            ) {
                return 'failed';
            }

            const keyResponse = await fetch(secretKey.url(), options);
            signal.throwIfAborted();

            if (!keyResponse.ok) {
                return 'failed';
            }

            const keyPayload = (await keyResponse.json()) as {
                secretKey?: string;
            } | null;
            signal.throwIfAborted();

            // Another tab can replace the pending enrollment between reads.
            if (
                typeof keyPayload?.secretKey !== 'string' ||
                !keyPayload.secretKey ||
                new URL(qrPayload.url).searchParams.get('secret') !==
                    keyPayload.secretKey
            ) {
                return 'failed';
            }

            setSetupData({
                qrCodeSvg: qrPayload.svg,
                manualSetupKey: keyPayload.secretKey,
            });

            return 'loaded';
        } catch {
            return signal.aborted ? 'cancelled' : 'failed';
        }
    };

    return {
        setupData,
        recoveryCodesList,
        errors,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        fetchRecoveryCodes,
    };
};
