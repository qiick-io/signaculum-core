import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { Form, Head } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import InstanceSecuritySettingsController from '@/actions/App/Http/Controllers/Settings/InstanceSecuritySettingsController';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editSecurity } from '@/routes/instance/security';
import type { BreadcrumbItem, InstanceSettingsForm } from '@/types';

type SecurityInstanceSettings = Pick<
    InstanceSettingsForm,
    | 'password_policy'
    | 'breach_check'
    | 'login_max_attempts'
    | 'login_lockout_threshold'
    | 'login_lockout_minutes'
    | 'two_factor_required'
    | 'email_code_login_enabled'
>;

type Props = {
    instance: SecurityInstanceSettings;
    /** Length guidance of the saved password policy. */
    passwordGuidance: string;
    /** Set when no second-factor method is enabled, so no MFA requirement can be met (#169). */
    unavailableSecondFactor: { mfaRequiredOrganisationNames: string[] } | null;
};

function buildFormState(instance: SecurityInstanceSettings) {
    return {
        breach_check: instance.breach_check,
        login_max_attempts: instance.login_max_attempts,
        login_lockout_threshold: instance.login_lockout_threshold,
        login_lockout_minutes: instance.login_lockout_minutes,
        two_factor_required: instance.two_factor_required,
        email_code_login_enabled: instance.email_code_login_enabled,
    };
}

/**
 * Settings → Authentication & security: the fleet password policy, login attempts
 * and required two-factor authentication. Pattern from app-ui `settings.md` /
 * Excubia instance security, without Excubia's SSO section.
 */
export default function InstanceSecuritySettingsPage({
    instance,
    passwordGuidance,
    unavailableSecondFactor,
}: Props) {
    const { t } = useTranslation();
    const [form, setForm] = useState(() => buildFormState(instance));

    const breadcrumbs: BreadcrumbItem[] = settingsBreadcrumbs(
        t('settings.instance.securityNav.breadcrumb'),
        editSecurity(),
        t('settings.layout.title'),
        editProfile(),
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.instance.securityNav.head')} />

            <h1 className="sr-only">
                {t('settings.instance.securityNav.head')}
            </h1>

            <SettingsLayout>
                <Heading
                    variant="small"
                    title={t(
                        'settingsNavigation.items.authentication-security',
                    )}
                    description={t(
                        'settings.instance.securityNav.pageDescription',
                    )}
                />
                {unavailableSecondFactor ? (
                    <Alert variant="warning" className="mb-12">
                        <TriangleAlert />
                        <AlertTitle>
                            {t(
                                'settings.instance.secondFactorUnavailableTitle',
                            )}
                        </AlertTitle>
                        <AlertDescription>
                            <p>
                                {t(
                                    'settings.instance.secondFactorUnavailableDescription',
                                )}
                            </p>
                            {unavailableSecondFactor
                                .mfaRequiredOrganisationNames.length > 0 ? (
                                <p>
                                    {t(
                                        'settings.instance.secondFactorUnavailableOrganisations',
                                        {
                                            names: unavailableSecondFactor.mfaRequiredOrganisationNames.join(
                                                ', ',
                                            ),
                                        },
                                    )}
                                </p>
                            ) : null}
                        </AlertDescription>
                    </Alert>
                ) : null}

                <Form
                    {...InstanceSecuritySettingsController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    noValidate
                >
                    {({ processing, recentlySuccessful, errors }) => (
                        <>
                            <FormValidationFocus
                                summary={t('a11y.fixHighlightedFields')}
                                errors={errors}
                                isProcessing={processing}
                            />
                            <input
                                type="hidden"
                                name="two_factor_required"
                                value={form.two_factor_required ? '1' : '0'}
                            />
                            <input
                                type="hidden"
                                name="email_code_login_enabled"
                                value={
                                    form.email_code_login_enabled ? '1' : '0'
                                }
                            />
                            <input
                                type="hidden"
                                name="password_policy"
                                value={instance.password_policy}
                            />
                            <input
                                type="hidden"
                                name="breach_check"
                                value={form.breach_check ? '1' : '0'}
                            />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t('settings.instance.securityTitle')}
                                    description={t(
                                        'settings.instance.securityDescription',
                                    )}
                                />

                                <FieldGroup className="gap-6">
                                    <Field
                                        data-invalid={
                                            errors.password_policy
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel>
                                            {t(
                                                'settings.instance.passwordPolicy',
                                            )}
                                        </FieldLabel>
                                        <p className="text-sm font-medium">
                                            {t(
                                                'settings.instance.passwordPolicyStrong',
                                            )}
                                        </p>
                                        <FieldDescription>
                                            {passwordGuidance}
                                        </FieldDescription>
                                        <FieldDescription>
                                            {t(
                                                'settings.instance.passwordPolicyHint',
                                            )}
                                        </FieldDescription>
                                        <FieldError>
                                            {errors.password_policy}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.breach_check
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <div className="flex items-center gap-3">
                                            <Checkbox
                                                id="breach_check"
                                                checked={form.breach_check}
                                                onCheckedChange={(checked) =>
                                                    setForm((current) => ({
                                                        ...current,
                                                        breach_check:
                                                            checked === true,
                                                    }))
                                                }
                                                aria-describedby="password-reject-compromised-hint"
                                            />
                                            <FieldLabel htmlFor="breach_check">
                                                {t(
                                                    'settings.instance.passwordRejectCompromised',
                                                )}
                                            </FieldLabel>
                                        </div>
                                        <FieldDescription
                                            id="password-reject-compromised-hint"
                                            className="pl-8"
                                        >
                                            {t(
                                                'settings.instance.passwordRejectCompromisedHint',
                                            )}
                                        </FieldDescription>
                                        <FieldError>
                                            {errors.breach_check}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.login_max_attempts
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="login_max_attempts">
                                            {t(
                                                'settings.instance.loginMaxAttempts',
                                            )}
                                        </FieldLabel>
                                        <Input
                                            id="login_max_attempts"
                                            name="login_max_attempts"
                                            type="number"
                                            min={1}
                                            max={100}
                                            value={form.login_max_attempts}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    login_max_attempts: Number(
                                                        event.target.value,
                                                    ),
                                                }))
                                            }
                                            aria-invalid={
                                                errors.login_max_attempts
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.login_max_attempts
                                                    ? 'login-max-attempts-error'
                                                    : undefined
                                            }
                                        />
                                        <FieldError id="login-max-attempts-error">
                                            {errors.login_max_attempts}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.login_lockout_threshold
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="login_lockout_threshold">
                                            {t(
                                                'settings.instance.loginLockoutThreshold',
                                            )}
                                        </FieldLabel>
                                        <FieldDescription>
                                            {t(
                                                'settings.instance.loginLockoutThresholdDescription',
                                            )}
                                        </FieldDescription>
                                        <Input
                                            id="login_lockout_threshold"
                                            name="login_lockout_threshold"
                                            type="number"
                                            min={1}
                                            max={100}
                                            value={form.login_lockout_threshold}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    login_lockout_threshold:
                                                        Number(
                                                            event.target.value,
                                                        ),
                                                }))
                                            }
                                            aria-invalid={
                                                errors.login_lockout_threshold
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                        <FieldError>
                                            {errors.login_lockout_threshold}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.login_lockout_minutes
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="login_lockout_minutes">
                                            {t(
                                                'settings.instance.loginLockoutMinutes',
                                            )}
                                        </FieldLabel>
                                        <FieldDescription>
                                            {t(
                                                'settings.instance.loginLockoutMinutesDescription',
                                            )}
                                        </FieldDescription>
                                        <Input
                                            id="login_lockout_minutes"
                                            name="login_lockout_minutes"
                                            type="number"
                                            min={1}
                                            max={1440}
                                            value={form.login_lockout_minutes}
                                            onChange={(event) =>
                                                setForm((current) => ({
                                                    ...current,
                                                    login_lockout_minutes:
                                                        Number(
                                                            event.target.value,
                                                        ),
                                                }))
                                            }
                                            aria-invalid={
                                                errors.login_lockout_minutes
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                        <FieldError>
                                            {errors.login_lockout_minutes}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.two_factor_required
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <div className="flex items-center gap-3">
                                            <Checkbox
                                                id="two_factor_required"
                                                checked={
                                                    form.two_factor_required
                                                }
                                                onCheckedChange={(checked) =>
                                                    setForm((current) => ({
                                                        ...current,
                                                        two_factor_required:
                                                            checked === true,
                                                    }))
                                                }
                                                aria-invalid={
                                                    errors.two_factor_required
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.two_factor_required
                                                        ? 'two-factor-required-error'
                                                        : 'two-factor-required-hint'
                                                }
                                            />
                                            <FieldLabel htmlFor="two_factor_required">
                                                {t(
                                                    'settings.instance.twoFactorRequired',
                                                )}
                                            </FieldLabel>
                                        </div>
                                        <FieldDescription
                                            id="two-factor-required-hint"
                                            className="pl-8"
                                        >
                                            {t(
                                                'settings.instance.twoFactorRequiredHint',
                                            )}
                                        </FieldDescription>
                                        <FieldError id="two-factor-required-error">
                                            {errors.two_factor_required}
                                        </FieldError>
                                    </Field>

                                    <Field
                                        data-invalid={
                                            errors.email_code_login_enabled
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <div className="flex items-center gap-3">
                                            <Checkbox
                                                id="email_code_login_enabled"
                                                checked={
                                                    form.email_code_login_enabled
                                                }
                                                onCheckedChange={(checked) =>
                                                    setForm((current) => ({
                                                        ...current,
                                                        email_code_login_enabled:
                                                            checked === true,
                                                    }))
                                                }
                                                aria-describedby="email-code-login-hint"
                                            />
                                            <FieldLabel htmlFor="email_code_login_enabled">
                                                {t(
                                                    'settings.instance.emailCodeLoginEnabled',
                                                )}
                                            </FieldLabel>
                                        </div>
                                        <FieldDescription
                                            id="email-code-login-hint"
                                            className="pl-8"
                                        >
                                            {t(
                                                'settings.instance.emailCodeLoginEnabledHint',
                                            )}
                                        </FieldDescription>
                                        <FieldError>
                                            {errors.email_code_login_enabled}
                                        </FieldError>
                                    </Field>
                                </FieldGroup>
                            </div>

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                data-test="instance-security-settings-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}
