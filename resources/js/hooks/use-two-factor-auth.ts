import { useCallback, useState } from 'react';
import { qrCode, secretKey } from '@/routes/two-factor';

export type TwoFactorSetupData = {
    qrCodeSvg: string;
    manualSetupKey: string;
};

type SetupLoadResult = 'loaded' | 'failed' | 'cancelled';

export const OTP_MAX_LENGTH = 6;

/** Holds setup credentials together in component state, outside Inertia's HTTP state. */
export const useTwoFactorAuth = () => {
    const [setupData, setSetupData] = useState<TwoFactorSetupData | null>(null);

    const clearSetupData = useCallback((): void => {
        setSetupData(null);
    }, []);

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
        clearSetupData,
        fetchSetupData,
    };
};
