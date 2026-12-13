import { Form, router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { edit as editSecurity } from '@/routes/security';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

/**
 * Security settings: enroll or disable TOTP two-factor authentication.
 */
export default function ManageTwoFactor(props: Props) {
    const { t } = useTranslation();
    const { component } = usePage();
    const requiresConfirmation = props.requiresConfirmation ?? false;
    const twoFactorEnabled = props.twoFactorEnabled ?? false;

    const {
        setupData,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        errors,
    } = useTwoFactorAuth();
    const [setupPhase, setSetupPhase] = useState<'enabling' | 'loading' | null>(
        null,
    );
    const [hasSetupError, setHasSetupError] = useState(false);
    const setupRequestRef = useRef<AbortController | null>(null);
    const setupTriggerRef = useRef<HTMLButtonElement>(null);
    const setupCancelRef = useRef<HTMLButtonElement>(null);
    const previousTwoFactorEnabled = useRef(twoFactorEnabled);
    const isPreparingSetup = setupPhase !== null;

    const stopPreparingSetup = useCallback((): void => {
        setupRequestRef.current?.abort();
        setupRequestRef.current = null;
        setSetupPhase(null);
    }, []);

    useEffect(() => () => setupRequestRef.current?.abort(), []);

    useEffect(() => {
        if (previousTwoFactorEnabled.current && !twoFactorEnabled) {
            stopPreparingSetup();
            clearTwoFactorAuthData();
            setHasSetupError(false);
        }

        previousTwoFactorEnabled.current = twoFactorEnabled;
    }, [twoFactorEnabled, clearTwoFactorAuthData, stopPreparingSetup]);

    const loadSetup = async (setupRequest: AbortController): Promise<void> => {
        setSetupPhase('loading');
        const result = await fetchSetupData(setupRequest.signal);

        if (setupRequest.signal.aborted) {
            return;
        }

        if (result === 'failed' && setupCancelRef.current?.matches(':focus')) {
            setupTriggerRef.current?.focus({ preventScroll: true });
        }

        stopPreparingSetup();

        if (result === 'password-required') {
            // The protected Security page sets the return URL for password confirmation.
            router.visit(editSecurity(), { replace: true });
        } else if (result === 'failed') {
            setHasSetupError(true);
        }
    };

    const startSetup = (): void => {
        if (setupRequestRef.current) {
            return;
        }

        const setupRequest = new AbortController();
        setupRequestRef.current = setupRequest;
        setSetupPhase('enabling');
        setHasSetupError(false);
        clearSetupData();
        let shouldLoadSetup = false;

        const markSetupFailed = (): false => {
            if (!setupRequest.signal.aborted) {
                setHasSetupError(true);
            }

            return false;
        };

        // Fortify preserves a pending key and recreates it if another tab cleared it.
        router.visit(enable(), {
            preserveState: true,
            preserveScroll: true,
            onSuccess: (page) => {
                shouldLoadSetup =
                    page.component === component &&
                    page.props.canManageTwoFactor === true &&
                    (!requiresConfirmation ||
                        page.props.twoFactorEnabled !== true);
            },
            onError: markSetupFailed,
            onNetworkError: markSetupFailed,
            onFinish: () => {
                if (setupRequest.signal.aborted) {
                    return;
                }

                // Start reads once the enable visit and its redirect have finished.
                if (shouldLoadSetup) {
                    void loadSetup(setupRequest);
                } else {
                    stopPreparingSetup();
                }
            },
        });
    };

    const cancelSetup = (): void => {
        stopPreparingSetup();
        clearSetupData();
        setupTriggerRef.current?.focus({ preventScroll: true });
    };

    if (!(props.canManageTwoFactor ?? false)) {
        return null;
    }

    return (
        <div id="two-factor" className="scroll-mt-4 space-y-6">
            <Heading
                variant="small"
                title={t('settings.twoFactor.title')}
                description={t('settings.twoFactor.description')}
            />
            {twoFactorEnabled ? (
                <div className="flex flex-col items-start justify-start space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('settings.twoFactor.enabledDescription')}
                    </p>

                    <div className="relative inline">
                        <Form {...disable.form()}>
                            {({ processing }) => (
                                <Button
                                    variant="destructive"
                                    type="submit"
                                    disabled={processing}
                                >
                                    {t('settings.twoFactor.disable')}
                                </Button>
                            )}
                        </Form>
                    </div>

                    <TwoFactorRecoveryCodes
                        recoveryCodesList={recoveryCodesList}
                        fetchRecoveryCodes={fetchRecoveryCodes}
                        errors={errors}
                    />
                </div>
            ) : (
                <div className="flex flex-col items-start justify-start space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('settings.twoFactor.disabledDescription')}
                    </p>

                    <div className="flex items-center gap-2">
                        <Button
                            id="two-factor-setup-trigger"
                            ref={setupTriggerRef}
                            type="button"
                            aria-busy={isPreparingSetup}
                            aria-disabled={isPreparingSetup}
                            onClick={startSetup}
                        >
                            {isPreparingSetup && <Spinner aria-hidden="true" />}
                            {t('settings.twoFactor.enable')}
                        </Button>
                        {setupPhase === 'loading' && (
                            <Button
                                ref={setupCancelRef}
                                type="button"
                                variant="outline"
                                onClick={cancelSetup}
                            >
                                {t('common.cancel')}
                            </Button>
                        )}
                    </div>
                    {hasSetupError && (
                        <Alert variant="destructive">
                            <AlertDescription>
                                {t('settings.twoFactor.setup.loadFailed')}
                            </AlertDescription>
                        </Alert>
                    )}
                </div>
            )}

            <TwoFactorSetupModal
                onClose={clearSetupData}
                requiresConfirmation={requiresConfirmation}
                twoFactorEnabled={twoFactorEnabled}
                setupData={setupData}
                returnFocusTargetSelector="#two-factor-setup-trigger"
            />
        </div>
    );
}
