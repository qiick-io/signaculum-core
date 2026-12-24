import type { ColumnDef } from '@tanstack/react-table';
import { Form, Head, Link } from '@inertiajs/react';
import { Building2, Ellipsis, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationController from '@/actions/App/Http/Controllers/OrganisationController';
import { DataTable } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { OrganisationListSearch } from '@/components/organisations/organisation-list-search';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useSlugAutofill } from '@/hooks/use-slug-autofill';
import { fieldKeyFinalize, fieldKeyInput } from '@/lib/slugify';
import AppLayout from '@/layouts/app-layout';
import {
    index as organisationsIndex,
    settings as organisationSettings,
    show as organisationsShow,
} from '@/routes/organisations';
import type { BreadcrumbItem, Paginated } from '@/types';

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
    editableOrganisationIds,
    search,
}: {
    organisations: Paginated<OrganisationRow>;
    editableOrganisationIds: string[];
    search: string;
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
                    data-row-primary-action
                    className="flex min-h-6 items-center rounded-sm font-medium underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring"
                >
                    <TruncatedText text={organisation.name} />
                </Link>
            ),
        },
        {
            id: 'slug',
            header: t('organisations.slug'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) => row.original.slug,
        },
        {
            id: 'actions',
            header: t('common.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row: { original: organisation } }) =>
                editableOrganisationIds.includes(organisation.id) ? (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <HeaderIconButton
                                type="button"
                                size="icon-sm"
                                label={t('a11y.moreActions')}
                            >
                                <Ellipsis aria-hidden="true" />
                            </HeaderIconButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem asChild>
                                <Link
                                    href={organisationSettings(organisation.id)}
                                >
                                    <Pencil aria-hidden="true" />
                                    {t('common.edit')}
                                </Link>
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                ) : null,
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
                        transform={(data) => ({
                            ...data,
                            // fieldKeyFinalize: keep valid manual `_` (alpha_dash);
                            // slugify would rewrite hero_title → hero-title.
                            slug: fieldKeyFinalize(String(data.slug ?? '')),
                        })}
                        onSuccess={() => {
                            setSlug('');
                            setHasEditedSlug(false);
                        }}
                        noValidate
                    >
                        {({ processing, errors }) => (
                            <FieldGroup className="gap-4">
                                <p className="text-sm text-muted-foreground">
                                    {t('organisations.requiredHint')}
                                </p>
                                <Field
                                    data-invalid={
                                        errors.name ? true : undefined
                                    }
                                >
                                    <FieldLabel htmlFor="name">
                                        {t('organisations.nameRequired')}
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
                                            setSlug(
                                                fieldKeyInput(
                                                    event.target.value,
                                                ),
                                            );
                                        }}
                                        onBlur={() =>
                                            setSlug((current) =>
                                                fieldKeyFinalize(current),
                                            )
                                        }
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

                    {organisations.total === 0 && search === '' ? (
                        <PageEmptyState
                            icon={Building2}
                            title={t('organisations.emptyTitle')}
                            description={t('organisations.emptyDescription')}
                        />
                    ) : (
                        <div className="space-y-4">
                            <OrganisationListSearch
                                search={search}
                                placeholder={t('organisations.search')}
                                only={[
                                    'organisations',
                                    'editableOrganisationIds',
                                    'search',
                                ]}
                            />
                            <DataTable
                                data={organisations.data}
                                pagination={organisations}
                                columns={columns}
                                getRowId={(organisation) => organisation.id}
                                emptyState={
                                    <span className="text-muted-foreground">
                                        {t('filterBar.noResultsTitle')}
                                    </span>
                                }
                            />
                        </div>
                    )}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
