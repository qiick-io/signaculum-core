import { Form } from '@inertiajs/react';
import { Eye, EyeOff, LockKeyhole, RefreshCw } from 'lucide-react';
import { useRef, useState } from 'react';
import { Trans, useTranslation } from 'react-i18next';
import AlertError from '@/components/alert-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { identityProof } from '@/lib/identity-confirmation';
import { recoveryCodes, regenerateRecoveryCodes } from '@/routes/two-factor';

/**
 * Security settings: view and regenerate one-time 2FA recovery codes.
 */
export default function TwoFactorRecoveryCodes() {
    const { t } = useTranslation();
    const [codes, setCodes] = useState<string[] | null>(null);
    const [isLoading, setIsLoading] = useState(false);
    const [hasError, setHasError] = useState(false);
    const codesSectionRef = useRef<HTMLDivElement | null>(null);
    const codesAreVisible = codes !== null;

    const loadCodes = async () => {
        setIsLoading(true);
        setHasError(false);
        setCodes(null);

        try {
            const headers = { Accept: 'application/json' };
            const url = recoveryCodes.url();
            let response = await fetch(url, { headers, cache: 'no-store' });

            if (response.status === 423) {
                const proof = await identityProof(response);
                if (!proof) {
                    return;
                }

                response = await fetch(url, {
                    headers: { ...headers, 'X-Step-Up-Proof': proof },
                    cache: 'no-store',
                });
            }

            if (!response.ok) {
                setHasError(true);
                return;
            }

            setCodes((await response.json()) as string[]);
            setTimeout(() => {
                codesSectionRef.current?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'nearest',
                });
            });
        } catch {
            setHasError(true);
        } finally {
            setIsLoading(false);
        }
    };

    const toggleCodesVisibility = () => {
        if (codesAreVisible) {
            setCodes(null);
        } else {
            void loadCodes();
        }
    };

    const RecoveryCodeIconComponent = codesAreVisible ? EyeOff : Eye;

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex gap-3">
                    <LockKeyhole className="size-4" aria-hidden="true" />
                    {t('settings.twoFactor.recoveryCodes.title')}
                </CardTitle>
                <CardDescription>
                    {t('settings.twoFactor.recoveryCodes.description')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <div className="flex flex-col gap-3 select-none sm:flex-row sm:items-center sm:justify-between">
                    <Button
                        onClick={toggleCodesVisibility}
                        className="w-fit"
                        disabled={isLoading}
                        aria-expanded={codesAreVisible}
                        aria-controls="recovery-codes-section"
                    >
                        <RecoveryCodeIconComponent
                            className="size-4"
                            aria-hidden="true"
                        />
                        {codesAreVisible
                            ? t('settings.twoFactor.recoveryCodes.hide')
                            : t('settings.twoFactor.recoveryCodes.view')}
                    </Button>

                    {codesAreVisible && (
                        <Form
                            {...regenerateRecoveryCodes.form()}
                            options={{ preserveScroll: true }}
                            onSuccess={loadCodes}
                        >
                            {({ processing }) => (
                                <Button
                                    variant="secondary"
                                    type="submit"
                                    disabled={processing}
                                    aria-describedby="regenerate-warning"
                                >
                                    <RefreshCw />{' '}
                                    {t(
                                        'settings.twoFactor.recoveryCodes.regenerate',
                                    )}
                                </Button>
                            )}
                        </Form>
                    )}
                </div>
                {hasError && (
                    <AlertError
                        errors={[
                            t('settings.twoFactor.recoveryCodes.loadFailed'),
                        ]}
                    />
                )}
                <div
                    id="recovery-codes-section"
                    hidden={!codesAreVisible}
                    ref={codesSectionRef}
                >
                    {codes && codes.length > 0 && (
                        <ul
                            className="mt-3 grid gap-1 rounded-lg bg-muted p-4 font-mono text-sm"
                            aria-label={t(
                                'settings.twoFactor.recoveryCodes.listLabel',
                            )}
                        >
                            {codes.map((code) => (
                                <li key={code}>{code}</li>
                            ))}
                        </ul>
                    )}
                    {codesAreVisible && (
                        <p
                            id="regenerate-warning"
                            className="mt-3 text-xs text-muted-foreground"
                        >
                            <Trans
                                i18nKey="settings.twoFactor.recoveryCodes.regenerateHint"
                                components={{
                                    bold: <span className="font-bold" />,
                                }}
                            />
                        </p>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}
