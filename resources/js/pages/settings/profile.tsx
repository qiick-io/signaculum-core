import { Form, Head, Link, usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/delete-user';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { timezoneComboboxOptions } from '@/lib/timezone-combobox-options';
import { Separator } from '@/components/ui/separator';
import { useAppearance } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit, exportMethod } from '@/routes/profile';
import { send } from '@/routes/verification';
import type { BreadcrumbItem } from '@/types';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';

const themeModes = ['system', 'light', 'dark'] as const;

/**
 * User profile settings: name, email, locale and timezone (fleet / instituta shape).
 */
export default function Profile({
    mustVerifyEmail,
    status,
    timezones,
    canDeleteAccount = true,
}: {
    mustVerifyEmail: boolean;
    status?: string;
    timezones: string[];
    canDeleteAccount?: boolean;
}) {
    const { t } = useTranslation();
    const { auth, availableLocales, locale: pageLocale } = usePage().props;
    const user = auth.user;
    const [locale, setLocale] = useState(user?.locale ?? pageLocale ?? 'en');
    const [timezone, setTimezone] = useState(user?.timezone ?? 'UTC');
    const timezoneOptions = useMemo(
        () => timezoneComboboxOptions(timezones, timezone),
        [timezones, timezone],
    );

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('settings.profile.breadcrumb'),
            href: edit(),
        },
    ];

    if (!user) {
        return null;
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.profile.head')} />

            <h1 className="sr-only">{t('settings.profile.head')}</h1>

            <SettingsLayout>
                <div className="space-y-12">
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.profile.title')}
                            description={t('settings.profile.description')}
                        />

                        <Form
                            {...ProfileController.update.form()}
                            options={{
                                preserveScroll: true,
                            }}
                            className="space-y-6"
                            noValidate
                        >
                            {({ processing, recentlySuccessful, errors }) => (                                <>
                                    <FocusValidationErrors errors={errors} isProcessing={processing} />
                                    <FieldGroup className="gap-6">
                                        <Field
                                            data-invalid={
                                                errors.first_name
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="first_name">
                                                {t('common.firstName')}
                                            </FieldLabel>

                                            <Input
                                                id="first_name"
                                                className="mt-1 block w-full"
                                                defaultValue={user.first_name}
                                                name="first_name"
                                                required
                                                autoComplete="given-name"
                                                placeholder={t(
                                                    'common.firstName',
                                                )}
                                                aria-invalid={
                                                    errors.first_name
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.first_name
                                                        ? 'first-name-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="first-name-error">
                                                {errors.first_name}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.last_name
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="last_name">
                                                {t('common.lastName')}
                                            </FieldLabel>

                                            <Input
                                                id="last_name"
                                                className="mt-1 block w-full"
                                                defaultValue={
                                                    user.last_name ?? ''
                                                }
                                                name="last_name"
                                                autoComplete="family-name"
                                                placeholder={t(
                                                    'common.lastName',
                                                )}
                                                aria-invalid={
                                                    errors.last_name
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.last_name
                                                        ? 'last-name-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="last-name-error">
                                                {errors.last_name}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.email ? true : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="email">
                                                {t('common.emailAddress')}
                                            </FieldLabel>

                                            <Input
                                                id="email"
                                                type="email"
                                                className="mt-1 block w-full"
                                                defaultValue={user.email}
                                                name="email"
                                                required
                                                autoComplete="username"
                                                placeholder={t(
                                                    'common.emailAddress',
                                                )}
                                                aria-invalid={
                                                    errors.email
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.email
                                                        ? 'email-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="email-error">
                                                {errors.email}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.locale ? true : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="locale">
                                                {t('settings.profile.locale')}
                                            </FieldLabel>

                                            <Select
                                                name="locale"
                                                required
                                                value={locale}
                                                onValueChange={setLocale}
                                            >
                                                <SelectTrigger
                                                    id="locale"
                                                    className="w-full"
                                                    aria-invalid={
                                                        errors.locale
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        errors.locale
                                                            ? 'locale-error'
                                                            : undefined
                                                    }
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {Object.entries(
                                                        availableLocales,
                                                    ).map(([code, label]) => (
                                                        <SelectItem
                                                            key={code}
                                                            value={code}
                                                        >
                                                            {label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>

                                            <FieldError id="locale-error">
                                                {errors.locale}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.timezone
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="timezone">
                                                {t('settings.profile.timezone')}
                                            </FieldLabel>

                                            <Combobox
                                                id="timezone"
                                                name="timezone"
                                                required
                                                options={timezoneOptions}
                                                value={timezone}
                                                onValueChange={setTimezone}
                                                aria-invalid={
                                                    errors.timezone
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.timezone
                                                        ? 'timezone-error'
                                                        : undefined
                                                }
                                                className="w-full"
                                            />

                                            <FieldError id="timezone-error">
                                                {errors.timezone}
                                            </FieldError>
                                        </Field>
                                    </FieldGroup>

                                    {mustVerifyEmail &&
                                        user.email_verified_at === null && (
                                            <div>
                                                <p className="-mt-4 text-sm text-muted-foreground">
                                                    {t(
                                                        'settings.profile.unverified',
                                                    )}{' '}
                                                    <Link
                                                        href={send()}
                                                        as="button"
                                                        className="text-foreground underline decoration-muted-foreground underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current!"
                                                    >
                                                        {t(
                                                            'settings.profile.resend',
                                                        )}
                                                    </Link>
                                                </p>

                                                {status ===
                                                    'verification-link-sent' && (
                                                    <div className="mt-2 text-sm font-medium text-success">
                                                        {t(
                                                            'settings.profile.linkSent',
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                    <SettingsFormActions
                                        processing={processing}
                                        recentlySuccessful={recentlySuccessful}
                                        data-test="update-profile-button"
                                    />
                                </>
                            )}
                        </Form>
                    </div>

                    <Separator />

                    <PersonalThemePreference />

                    <Separator />

                    <AccountDataExport />

                    <Separator />

                    {canDeleteAccount ? (
                        <DeleteUser />
                    ) : (
                        <div className="space-y-2">
                            <Heading
                                variant="small"
                                title={t('settings.deleteAccount.title')}
                                description={t(
                                    'settings.deleteAccount.directoryManagedDescription',
                                )}
                            />
                        </div>
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}

/** Applies a browser colour mode independently of the installation theme. */
function PersonalThemePreference() {
    const { t } = useTranslation();
    const { appearance, updateAppearance } = useAppearance();

    return (
        <Field>
            <FieldLabel htmlFor="personal-theme">
                {t('settings.profile.personalTheme')}
            </FieldLabel>
            <Select
                value={appearance}
                onValueChange={(selectedValue) => {
                    const selectedMode = themeModes.find(
                        (mode) => mode === selectedValue,
                    );

                    if (selectedMode) {
                        updateAppearance(selectedMode);
                    }
                }}
            >
                <SelectTrigger
                    id="personal-theme"
                    className="w-full"
                    aria-describedby="personal-theme-description"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {themeModes.map((mode) => (
                        <SelectItem key={mode} value={mode}>
                            {t(`settings.appearance.${mode}`)}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldDescription id="personal-theme-description">
                {t('settings.profile.personalThemeDescription')}
            </FieldDescription>
        </Field>
    );
}

/** Downloads the signed-in user’s export through the account export endpoint. */
function AccountDataExport() {
    const { t } = useTranslation();

    return (
        <div className="space-y-4">
            <Heading
                variant="small"
                title={t('settings.profile.exportTitle')}
                description={t('settings.profile.exportDescription')}
            />
            <Button asChild variant="outline" className="w-fit">
                <a
                    href={exportMethod.url()}
                    data-test="download-account-export"
                >
                    <Download className="size-4" aria-hidden />
                    {t('settings.profile.exportDownload')}
                </a>
            </Button>
        </div>
    );
}

function FocusValidationErrors({
    errors,
    isProcessing = false,
}: {
    errors: Record<string, unknown>;
    isProcessing?: boolean;
}) {
    const { t } = useTranslation();
    useFocusFirstInvalid(errors, {
        summary: t('a11y.fixHighlightedFields'),
        isProcessing,
    });

    return null;
}

