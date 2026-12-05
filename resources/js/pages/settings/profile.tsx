import { Form, Head, Link, usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useTranslation } from 'react-i18next';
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
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';
import { Separator } from '@/components/ui/separator';
import { useAppearance } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit, exportMethod } from '@/routes/profile';
import { send } from '@/routes/verification';
import type { BreadcrumbItem } from '@/types';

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
                            {({ processing, recentlySuccessful, errors }) => (
                                <>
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

                                            <NativeSelect
                                                id="locale"
                                                name="locale"
                                                required
                                                defaultValue={
                                                    user.locale ??
                                                    pageLocale ??
                                                    'en'
                                                }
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
                                                {Object.entries(
                                                    availableLocales,
                                                ).map(([code, label]) => (
                                                    <NativeSelectOption
                                                        key={code}
                                                        value={code}
                                                    >
                                                        {label}
                                                    </NativeSelectOption>
                                                ))}
                                            </NativeSelect>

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

                                            <NativeSelect
                                                id="timezone"
                                                name="timezone"
                                                required
                                                defaultValue={
                                                    user.timezone ?? 'UTC'
                                                }
                                                className="w-full"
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
                                            >
                                                {timezones.map((timezone) => (
                                                    <NativeSelectOption
                                                        key={timezone}
                                                        value={timezone}
                                                    >
                                                        {timezone}
                                                    </NativeSelectOption>
                                                ))}
                                            </NativeSelect>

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
            <NativeSelect
                id="personal-theme"
                value={appearance}
                aria-describedby="personal-theme-description"
                onChange={(event) => {
                    const selectedMode = themeModes.find(
                        (mode) => mode === event.target.value,
                    );

                    if (selectedMode) {
                        updateAppearance(selectedMode);
                    }
                }}
            >
                {themeModes.map((mode) => (
                    <NativeSelectOption key={mode} value={mode}>
                        {t(`settings.appearance.${mode}`)}
                    </NativeSelectOption>
                ))}
            </NativeSelect>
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
