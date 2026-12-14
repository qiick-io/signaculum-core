import { Form } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { Check, Copy, ScanLine } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupButton,
    InputGroupInput,
} from '@/components/ui/input-group';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { useAppearance } from '@/hooks/use-appearance';
import { useReturnFocus } from '@/hooks/use-return-focus';
import type { TwoFactorSetupData } from '@/hooks/use-two-factor-auth';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { copyTextToClipboard } from '@/lib/clipboard';
import { confirm } from '@/routes/two-factor';

function GridScanIcon() {
    return (
        <div className="mb-3 rounded-full border border-border bg-card p-0.5 shadow-sm">
            <div className="relative overflow-hidden rounded-full border border-border bg-muted p-2.5">
                <div className="absolute inset-0 grid grid-cols-5 opacity-50">
                    {Array.from({ length: 5 }, (_, i) => (
                        <div
                            key={`col-${i + 1}`}
                            className="border-r border-border last:border-r-0"
                        />
                    ))}
                </div>
                <div className="absolute inset-0 grid grid-rows-5 opacity-50">
                    {Array.from({ length: 5 }, (_, i) => (
                        <div
                            key={`row-${i + 1}`}
                            className="border-b border-border last:border-b-0"
                        />
                    ))}
                </div>
                <ScanLine className="relative z-20 size-6 text-foreground" />
            </div>
        </div>
    );
}

/** Shows a fresh QR code and its matching manual key. */
function TwoFactorSetupStep({
    qrCodeSvg,
    manualSetupKey,
    buttonText,
    onNextStep,
}: TwoFactorSetupData & {
    buttonText: string;
    onNextStep: () => void;
}) {
    const { t } = useTranslation();
    const { resolvedAppearance } = useAppearance();
    const setupKeyFieldRef = useRef<HTMLInputElement>(null);
    const [hasCopied, setHasCopied] = useState(false);
    const IconComponent = hasCopied ? Check : Copy;

    const copySetupKey = async (): Promise<void> => {
        setHasCopied(
            await copyTextToClipboard(manualSetupKey, setupKeyFieldRef.current),
        );
    };

    return (
        <>
            <div className="mx-auto flex max-w-md overflow-hidden">
                <div className="mx-auto aspect-square w-64 rounded-lg border border-border">
                    <div className="z-10 flex h-full w-full items-center justify-center p-5">
                        <div
                            aria-hidden="true"
                            className="aspect-square w-full rounded-lg bg-white p-2 [&_svg]:size-full"
                            dangerouslySetInnerHTML={{ __html: qrCodeSvg }}
                            style={{
                                filter:
                                    resolvedAppearance === 'dark'
                                        ? 'invert(1) brightness(1.5)'
                                        : undefined,
                            }}
                        />
                    </div>
                </div>
            </div>

            <div className="flex w-full space-x-5">
                <Button className="w-full" onClick={onNextStep}>
                    {buttonText}
                </Button>
            </div>

            <div className="relative flex w-full items-center justify-center">
                <div className="absolute inset-0 top-1/2 h-px w-full bg-border" />
                <span className="relative bg-card px-2 py-1">
                    {t('settings.twoFactor.setup.manualEntry')}
                </span>
            </div>

            <InputGroup>
                <InputGroupInput
                    ref={setupKeyFieldRef}
                    aria-label={t('settings.twoFactor.setup.setupKey')}
                    readOnly
                    value={manualSetupKey}
                    className="font-mono"
                />
                <InputGroupAddon align="inline-end">
                    <InputGroupButton
                        size="icon-xs"
                        aria-label={t('secretOnce.copy')}
                        onClick={() => void copySetupKey()}
                    >
                        <IconComponent aria-hidden="true" />
                    </InputGroupButton>
                </InputGroupAddon>
            </InputGroup>
        </>
    );
}

/** Asks for the authenticator code before marking enrollment complete. */
function TwoFactorVerificationStep({
    onClose,
    onBack,
}: {
    onClose: () => void;
    onBack: () => void;
}) {
    const { t } = useTranslation();
    const [code, setCode] = useState<string>('');
    const pinInputContainerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        setTimeout(() => {
            pinInputContainerRef.current?.querySelector('input')?.focus();
        }, 0);
    }, []);

    return (
        <Form
            {...confirm.form()}
            onSuccess={() => onClose()}
            resetOnError
            resetOnSuccess
        >
            {({
                processing,
                errors,
            }: {
                processing: boolean;
                errors?: { confirmTwoFactorAuthentication?: { code?: string } };
            }) => (
                <>
                    <div
                        ref={pinInputContainerRef}
                        className="relative w-full space-y-3"
                    >
                        <div className="flex w-full flex-col items-center space-y-3 py-2">
                            <InputOTP
                                id="otp"
                                name="code"
                                aria-label={t(
                                    'settings.twoFactor.setup.authenticationCode',
                                )}
                                maxLength={OTP_MAX_LENGTH}
                                onChange={setCode}
                                disabled={processing}
                                pattern={REGEXP_ONLY_DIGITS}
                                autoFocus
                            >
                                <InputOTPGroup>
                                    {Array.from(
                                        { length: OTP_MAX_LENGTH },
                                        (_, index) => (
                                            <InputOTPSlot
                                                key={index}
                                                index={index}
                                            />
                                        ),
                                    )}
                                </InputOTPGroup>
                            </InputOTP>
                            <InputError
                                message={
                                    errors?.confirmTwoFactorAuthentication?.code
                                }
                            />
                        </div>

                        <div className="flex w-full space-x-5">
                            <Button
                                type="button"
                                variant="outline"
                                className="flex-1"
                                onClick={onBack}
                                disabled={processing}
                            >
                                {t('common.back')}
                            </Button>
                            <Button
                                type="submit"
                                className="flex-1"
                                disabled={
                                    processing || code.length < OTP_MAX_LENGTH
                                }
                            >
                                {t('common.confirm')}
                            </Button>
                        </div>
                    </div>
                </>
            )}
        </Form>
    );
}

type Props = {
    onClose: () => void;
    requiresConfirmation: boolean;
    twoFactorEnabled: boolean;
    setupData: TwoFactorSetupData | null;
    /** Focus the setup trigger after dismissal, including when it opened after a form submission. */
    returnFocusTargetSelector: string;
};

/**
 * Modal that walks through QR / setup-key enrolment and optional OTP confirmation.
 */
export default function TwoFactorSetupModal({
    onClose,
    requiresConfirmation,
    twoFactorEnabled,
    setupData,
    returnFocusTargetSelector,
}: Props) {
    const { t } = useTranslation();
    const returnFocus = useReturnFocus(returnFocusTargetSelector);
    const [showVerificationStep, setShowVerificationStep] =
        useState<boolean>(false);

    const modalConfig = useMemo<{
        title: string;
        description: string;
        buttonText: string;
    }>(() => {
        if (twoFactorEnabled) {
            return {
                title: t('settings.twoFactor.setup.enabledTitle'),
                description: t('settings.twoFactor.setup.enabledDescription'),
                buttonText: t('common.close'),
            };
        }

        if (showVerificationStep) {
            return {
                title: t('settings.twoFactor.setup.verifyTitle'),
                description: t('settings.twoFactor.setup.verifyDescription'),
                buttonText: t('common.continue'),
            };
        }

        return {
            title: t('settings.twoFactor.setup.enableTitle'),
            description: t('settings.twoFactor.setup.enableDescription'),
            buttonText: t('common.continue'),
        };
    }, [twoFactorEnabled, showVerificationStep, t]);

    const handleClose = useCallback(() => {
        setShowVerificationStep(false);
        onClose();
    }, [onClose]);

    const handleModalNextStep = useCallback(() => {
        if (requiresConfirmation && !twoFactorEnabled) {
            setShowVerificationStep(true);

            return;
        }

        handleClose();
    }, [requiresConfirmation, twoFactorEnabled, handleClose]);

    return (
        <Dialog
            open={setupData !== null}
            onOpenChange={(open) => !open && handleClose()}
        >
            <DialogContent
                className="sm:max-w-md"
                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
            >
                <DialogHeader className="flex items-center justify-center">
                    <GridScanIcon />
                    <DialogTitle>{modalConfig.title}</DialogTitle>
                    <DialogDescription className="text-center">
                        {modalConfig.description}
                    </DialogDescription>
                </DialogHeader>

                <div className="flex flex-col items-center space-y-5">
                    {showVerificationStep ? (
                        <TwoFactorVerificationStep
                            onClose={handleClose}
                            onBack={() => setShowVerificationStep(false)}
                        />
                    ) : (
                        setupData && (
                            <TwoFactorSetupStep
                                {...setupData}
                                buttonText={modalConfig.buttonText}
                                onNextStep={handleModalNextStep}
                            />
                        )
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
