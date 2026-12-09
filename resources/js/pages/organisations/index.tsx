import type { ColumnDef } from '@tanstack/react-table';
import { Form, Head, Link } from '@inertiajs/react';
import { Building2, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationController from '@/actions/App/Http/Controllers/OrganisationController';
import { DataTable } from '@/components/admin/data-table';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useSlugAutofill } from '@/hooks/use-slug-autofill';
import AppLayout from '@/layouts/app-layout';
import {
    index as organisationsIndex,
    show as organisationsShow,
} from '@/routes/organisations';
import type { BreadcrumbItem } from '@/types';

type OrganisationRow = {
    id: string;
    name: string;
    slug: string;
};

/**
 * Organisations the signed-in user belongs to (instance admins see every organisation).
 */
export default function OrganisationsIndex({
    organisations,
}: {
    organisations: OrganisationRow[];
}) {
    const { t } = useTranslation();
    const [slug, setSlug] = useState('');
    const { suggestSlug, setHasEditedSlug } = useSlugAutofill();

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('organisations.breadcrumb'),
            href: organisationsIndex(),
        },
    ];

    const columns: ColumnDef<OrganisationRow>[] = [
        {
            id: 'name',
            header: t('common.name'),
            cell: ({ row: { original: organisation } }) => (
                <Link
                    href={organisationsShow(organisation.id)}
                    className="font-medium underline-offset-4 hover:underline"
                >
                    {organisation.name}
                </Link>
            ),
        },
        {
            id: 'slug',
            header: t('organisations.slug'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) => row.original.slug,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('organisations.head')} />

            <h1 className="sr-only">{t('organisations.head')}</h1>

            <PageLayout scrollContent>
                <div className="space-y-8">
                    <Heading
                        title={t('organisations.title')}
                        description={t('organisations.description')}
                    />

                    <Form
                        {...OrganisationController.store.form()}
                        className="max-w-xl space-y-4"
                        resetOnSuccess
                        onSuccess={() => {
                            setSlug('');
                            setHasEditedSlug(false);
                        }}
                        noValidate
                    >
                        {({ processing, errors }) => (
                            <FieldGroup className="gap-4">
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
                                        onChange={(event) => {
                                            const suggestion = suggestSlug(
                                                event.target.value,
                                            );

                                            if (suggestion !== undefined) {
                                                setSlug(suggestion);
                                            }
                                        }}
                                        required
                                        aria-invalid={
                                            errors.name ? true : undefined
                                        }
                                    />
                                    <FieldError>{errors.name}</FieldError>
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
                                        value={slug}
                                        onChange={(event) => {
                                            setHasEditedSlug(true);
                                            setSlug(event.target.value);
                                        }}
                                        autoCorrect="off"
                                        autoCapitalize="none"
                                        spellCheck={false}
                                        aria-invalid={
                                            errors.slug ? true : undefined
                                        }
                                    />
                                    <FieldError>{errors.slug}</FieldError>
                                </Field>

                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="w-fit"
                                >
                                    <Plus />
                                    {t('organisations.create')}
                                </Button>
                            </FieldGroup>
                        )}
                    </Form>

                    {organisations.length === 0 ? (
                        <PageEmptyState
                            icon={Building2}
                            title={t('organisations.emptyTitle')}
                            description={t('organisations.emptyDescription')}
                        />
                    ) : (
                        <DataTable
                            data={organisations}
                            columns={columns}
                            getRowId={(organisation) => organisation.id}
                        />
                    )}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
