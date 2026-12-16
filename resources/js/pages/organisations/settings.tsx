import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationController from '@/actions/App/Http/Controllers/OrganisationController';
import OrganisationBrandingController from '@/actions/App/Http/Controllers/OrganisationBrandingController';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import {
    OrganisationViewTabs,
    type OrganisationView,
} from '@/components/organisations/organisation-view-tabs';
import { BrandingFileField } from '@/components/settings/branding-file-field';
import { Button } from '@/components/ui/button';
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
import {
    index as organisationsIndex,
    settings as organisationSettings,
    show as organisationsShow,
} from '@/routes/organisations';
import type { BreadcrumbItem } from '@/types';

type OrganisationSettingsProps = {
    organisation: {
        id: string;
        name: string;
        slug: string;
        is_mfa_required: boolean;
        brand_color: string | null;
        brand_color_dark: string | null;
        logo_url: string | null;
        logo_dark_url: string | null;
    };
    can: {
        update: boolean;
        delete: boolean;
    };
    view: OrganisationView;
};

/**
 * Organisation → Settings view: name/slug, MFA requirement, branding and delete.
 */
export default function OrganisationSettings({
    organisation,
    can,
    view,
}: OrganisationSettingsProps) {
    const { t } = useTranslation();
    const [isDeleteOpen, setIsDeleteOpen] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [isMfaRequired, setIsMfaRequired] = useState(
        organisation.is_mfa_required,
    );

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('organisations.breadcrumb'),
            href: organisationsIndex(),
        },
        {
            title: organisation.name,
            href: organisationsShow(organisation.id),
        },
        {
            title: t('organisations.views.settings'),
            href: organisationSettings(organisation.id),
        },
    ];

    const confirmDelete = () => {
        setIsDeleting(true);
        router.delete(
            OrganisationController.destroy.url({
                organisation: organisation.id,
            }),
            {
                onFinish: () => {
                    setIsDeleting(false);
                    setIsDeleteOpen(false);
                },
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={t('organisations.settings.head', {
                    name: organisation.name,
                })}
            />

            <h1 className="sr-only">
                {t('organisations.settings.head', { name: organisation.name })}
            </h1>

            <OrganisationViewTabs
                organisationId={organisation.id}
                view={view}
            />

            <PageLayout scrollContent>
                <div className="space-y-10">
                    <Heading
                        title={t('organisations.settings.title')}
                        description={t('organisations.settings.description')}
                    />

                    {can.update ? (
                        <Form
                            {...OrganisationController.update.form({
                                organisation: organisation.id,
                            })}
                            options={{ preserveScroll: true }}
                            className="max-w-xl space-y-4"
                            noValidate
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormValidationFocus
                                        summary={t('a11y.fixHighlightedFields')}
                                        errors={errors}
                                        isProcessing={processing}
                                    />
                                    <FieldGroup className="gap-4">
                                        <input
                                            type="hidden"
                                            name="is_mfa_required"
                                            value={isMfaRequired ? '1' : '0'}
                                        />

                                        <Field
                                            data-invalid={
                                                errors.name ? true : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="name">
                                                {t('common.name')}
                                            </FieldLabel>
                                            <Input
                                                id="name"
                                                name="name"
                                                defaultValue={organisation.name}
                                                required
                                            />
                                            <FieldError>
                                                {errors.name}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.slug ? true : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="slug">
                                                {t('organisations.slug')}
                                            </FieldLabel>
                                            <Input
                                                id="slug"
                                                name="slug"
                                                defaultValue={organisation.slug}
                                                required
                                            />
                                            <FieldError>
                                                {errors.slug}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                errors.is_mfa_required
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <div className="flex items-center gap-3">
                                                <Checkbox
                                                    id="is_mfa_required"
                                                    checked={isMfaRequired}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        setIsMfaRequired(
                                                            checked === true,
                                                        )
                                                    }
                                                    aria-describedby="is-mfa-required-hint is-mfa-required-revocation-hint"
                                                />
                                                <FieldLabel htmlFor="is_mfa_required">
                                                    {t(
                                                        'organisations.settings.requireMfa',
                                                    )}
                                                </FieldLabel>
                                            </div>
                                            <FieldDescription
                                                id="is-mfa-required-hint"
                                                className="pl-8"
                                            >
                                                {t(
                                                    'organisations.settings.requireMfaHint',
                                                )}
                                            </FieldDescription>
                                            <FieldDescription
                                                id="is-mfa-required-revocation-hint"
                                                className="pl-8"
                                            >
                                                {t(
                                                    'organisations.settings.requireMfaRevokesTokens',
                                                )}
                                            </FieldDescription>
                                            <FieldError>
                                                {errors.is_mfa_required}
                                            </FieldError>
                                        </Field>

                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-fit"
                                        >
                                            {t('common.save')}
                                        </Button>
                                    </FieldGroup>
                                </>
                            )}
                        </Form>
                    ) : null}

                    {can.update ? (
                        <div className="space-y-4">
                            <Heading
                                variant="small"
                                title={t(
                                    'organisations.settings.brandingTitle',
                                )}
                                description={t(
                                    'organisations.settings.brandingDescription',
                                )}
                            />

                            <Form
                                {...OrganisationBrandingController.update.form({
                                    organisation: organisation.id,
                                })}
                                encType="multipart/form-data"
                                options={{ preserveScroll: true }}
                                className="max-w-xl space-y-4"
                                noValidate
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <FormValidationFocus
                                            summary={t(
                                                'a11y.fixHighlightedFields',
                                            )}
                                            errors={errors}
                                            isProcessing={processing}
                                        />
                                        <FieldGroup className="gap-4">
                                            <Field
                                                data-invalid={
                                                    errors.brand_color
                                                        ? true
                                                        : undefined
                                                }
                                            >
                                                <FieldLabel htmlFor="brand_color">
                                                    {t(
                                                        'organisations.settings.brandColor',
                                                    )}
                                                </FieldLabel>
                                                <Input
                                                    id="brand_color"
                                                    name="brand_color"
                                                    type="text"
                                                    placeholder={t(
                                                        'organisations.settings.brandColorPlaceholder',
                                                    )}
                                                    defaultValue={
                                                        organisation.brand_color ??
                                                        ''
                                                    }
                                                />
                                                <FieldError>
                                                    {errors.brand_color}
                                                </FieldError>
                                            </Field>

                                            <Field
                                                data-invalid={
                                                    errors.brand_color_dark
                                                        ? true
                                                        : undefined
                                                }
                                            >
                                                <FieldLabel htmlFor="brand_color_dark">
                                                    {t(
                                                        'organisations.settings.brandColorDark',
                                                    )}
                                                </FieldLabel>
                                                <Input
                                                    id="brand_color_dark"
                                                    name="brand_color_dark"
                                                    type="text"
                                                    placeholder={t(
                                                        'organisations.settings.brandColorDarkPlaceholder',
                                                    )}
                                                    defaultValue={
                                                        organisation.brand_color_dark ??
                                                        ''
                                                    }
                                                />
                                                <FieldError>
                                                    {errors.brand_color_dark}
                                                </FieldError>
                                            </Field>

                                            <BrandingFileField
                                                name="logo"
                                                label={t(
                                                    'organisations.settings.logo',
                                                )}
                                                accept="image/png,image/jpeg,image/webp,image/svg+xml"
                                                savedUrl={organisation.logo_url}
                                                error={errors.logo}
                                            />

                                            <BrandingFileField
                                                name="logo_dark"
                                                label={t(
                                                    'organisations.settings.logoDark',
                                                )}
                                                accept="image/png,image/jpeg,image/webp,image/svg+xml"
                                                savedUrl={
                                                    organisation.logo_dark_url
                                                }
                                                error={errors.logo_dark}
                                            />

                                            <Button
                                                type="submit"
                                                disabled={processing}
                                                className="w-fit"
                                            >
                                                {t(
                                                    'organisations.settings.saveBranding',
                                                )}
                                            </Button>
                                        </FieldGroup>
                                    </>
                                )}
                            </Form>
                        </div>
                    ) : null}

                    {can.delete ? (
                        <div className="space-y-3">
                            <Heading
                                variant="small"
                                title={t('organisations.danger.title')}
                                description={t(
                                    'organisations.danger.description',
                                )}
                            />
                            <Button
                                type="button"
                                variant="destructive"
                                className="w-fit"
                                data-test="organisation-delete"
                                onClick={() => setIsDeleteOpen(true)}
                            >
                                {t('common.delete')}
                            </Button>
                        </div>
                    ) : null}
                </div>
            </PageLayout>

            <ConfirmDestructiveDialog
                open={isDeleteOpen}
                onOpenChange={setIsDeleteOpen}
                title={t('organisations.danger.confirmTitle')}
                description={t('organisations.danger.confirmDescription')}
                confirmLabel={t('common.delete')}
                typedConfirmation={organisation.name}
                confirming={isDeleting}
                returnFocusTargetSelector='[data-test="organisation-delete"]'
                onConfirm={confirmDelete}
            />
        </AppLayout>
    );
}
