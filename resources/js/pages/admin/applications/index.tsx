import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppWindow, KeyRound, Pencil, Plus } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ApplicationFormDrawer } from '@/components/admin/application-form-drawer';
import { DataTable } from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { PageLayout } from '@/components/layout/page-layout';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import { Input } from '@/components/ui/input';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useClipboard } from '@/hooks/use-clipboard';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import type { FilterDefinition } from '@/lib/filter-bar';
import AppLayout from '@/layouts/app-layout';
import { activateLinkedTabOnSpace } from '@/lib/connected-apps-tab';
import { listPerPageQuery } from '@/lib/list-per-page';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { index as applicationsIndex } from '@/routes/admin/applications';
import { index as connectedApplicationsIndex } from '@/routes/connected-applications';
import type { AdminApplicationRow, BreadcrumbItem, Paginated } from '@/types';

type ApplicationSortField = 'name' | 'created_at' | 'updated_at';
type ApplicationSortDirection = 'asc' | 'desc';

const APPLICATION_SORT_FIELDS: ApplicationSortField[] = [
    'name',
    'created_at',
    'updated_at',
];

function isApplicationSortField(value: string): value is ApplicationSortField {
    return (APPLICATION_SORT_FIELDS as string[]).includes(value);
}

type Filters = {
    search?: string;
    registration_origin?: string | null;
    sort?: ApplicationSortField;
    direction?: ApplicationSortDirection;
};

/**
 * Admin → Applications: OIDC clients list with search, sort, pagination and a
 * create/edit drawer. Filters use the shared FilterBar (app-ui list-page rule).
 */
export default function AdminApplicationsIndex({
    applications: applicationsProp,
    filters = {},
    registrationOrigins,
    currentRegistrationOrigin,
    plainTextSecret = null,
}: {
    applications:
        | LaravelPaginated<AdminApplicationRow>
        | Paginated<AdminApplicationRow>;
    filters?: Filters;
    registrationOrigins: string[];
    currentRegistrationOrigin: string;
    plainTextSecret?: string | null;
}) {
    const applications = normalizePaginated(applicationsProp);
    const { t } = useTranslation();
    const { canManageApplications } = usePage().props.auth;
    const { can } = useCan();
    const canShowConnectedApps = can(PermissionEnum.CanShowApplications);
    const [, copy] = useClipboard();
    const registrationOrigin = filters.registration_origin ?? undefined;
    const registrationOriginLabel = t('admin.applications.registrationOrigin');

    const [search, setSearch] = useState(filters.search ?? '');
    const [sort, setSort] = useState<ApplicationSortField>(
        filters.sort ?? 'created_at',
    );
    const [direction, setDirection] = useState<ApplicationSortDirection>(
        filters.direction ?? 'desc',
    );
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<AdminApplicationRow | null>(null);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('admin.applications.title'),
                href: applicationsIndex.url(),
            },
        ],
        [t],
    );

    const visitFilters = useFilterBarVisit({
        only: ['applications', 'filters'],
    });

    useEffect(() => {
        setSearch(filters.search ?? '');
        setSort(filters.sort ?? 'created_at');
        setDirection(filters.direction ?? 'desc');
    }, [filters.search, filters.sort, filters.direction]);

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visitFilters({ search: value || null });
        },
        [visitFilters],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextSearch =
                overrides.search !== undefined ? overrides.search : search;
            const nextSort = overrides.sort ?? sort;
            const nextDirection = overrides.direction ?? direction;

            router.get(
                applicationsIndex.url({
                    query: {
                        search: nextSearch || undefined,
                        registration_origin: registrationOrigin,
                        sort: nextSort,
                        direction: nextDirection,
                        per_page: listPerPageQuery(applications.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [applications.per_page, direction, registrationOrigin, search, sort],
    );

    const openCreate = (): void => {
        setEditing(null);
        setDrawerOpen(true);
    };

    const openEdit = (application: AdminApplicationRow): void => {
        if (!application.can_update) {
            return;
        }

        setEditing(application);
        setDrawerOpen(true);
    };

    const handleDrawerOpenChange = (open: boolean): void => {
        if (open) {
            setDrawerOpen(true);

            return;
        }

        setDrawerOpen(false);
        setEditing(null);
    };

    const filterDefinitions: FilterDefinition[] = [
        {
            key: 'registration_origin',
            label: registrationOriginLabel,
            type: 'select',
            options: registrationOrigins.map((id) => ({
                value: id,
                label:
                    id === currentRegistrationOrigin
                        ? t('admin.applications.currentRegistrationOrigin', {
                              id: id.slice(0, 16),
                          })
                        : id.slice(0, 16),
            })),
        },
    ];

    const clearFilters = (): void => {
        setSearch('');
        visitFilters({ search: null, registration_origin: null });
    };

    const hasActiveFilters = search.trim() !== '' || !!registrationOrigin;
    const isListEmpty = applications.data.length === 0;
    const isFirstUse = isListEmpty && !hasActiveFilters;

    const changeSort = (nextSort: DataTableSort): void => {
        if (!isApplicationSortField(nextSort.id)) {
            return;
        }

        setSort(nextSort.id);
        setDirection(nextSort.direction);
        visit({ sort: nextSort.id, direction: nextSort.direction });
    };

    const columns: ColumnDef<AdminApplicationRow>[] = [
        {
            accessorKey: 'name',
            enableSorting: true,
            meta: { cellClassName: 'max-w-[16rem] font-medium' },
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('admin.applications.columns.name')}
                />
            ),
            cell: ({ row }) => <TruncatedText text={row.original.name} />,
        },
        {
            id: 'type',
            header: t('admin.applications.columns.type'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1.5">
                    <Badge variant="muted">
                        {row.original.is_confidential
                            ? t('admin.applications.type.confidential')
                            : t('admin.applications.type.public')}
                    </Badge>
                    {row.original.is_first_party ? (
                        <Badge variant="success">
                            {t('admin.applications.type.firstParty')}
                        </Badge>
                    ) : null}
                </div>
            ),
        },
        {
            id: 'redirect_uris',
            header: t('admin.applications.columns.redirectUris'),
            meta: { cellClassName: 'max-w-[18rem] text-muted-foreground' },
            cell: ({ row }) => (
                <TruncatedText
                    text={t('admin.applications.redirectUriCount', {
                        count: row.original.redirect_uris.length,
                    })}
                />
            ),
        },
        {
            accessorKey: 'registration_origin',
            header: registrationOriginLabel,
            meta: { cellClassName: 'max-w-[14rem] font-mono' },
            cell: ({ row }) => (
                <TruncatedText text={row.original.registration_origin ?? '—'} />
            ),
        },
        {
            id: 'actions',
            header: t('admin.applications.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) =>
                row.original.can_update ? (
                    <ButtonGroup
                        aria-label={t('admin.applications.columns.actions')}
                        className="ml-auto"
                    >
                        <HeaderIconButton
                            type="button"
                            variant="outline"
                            size="icon-sm"
                            label={t('admin.applications.actions.edit')}
                            onClick={() => openEdit(row.original)}
                        >
                            <Pencil className="size-3.5" />
                        </HeaderIconButton>
                    </ButtonGroup>
                ) : null,
        },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                canManageApplications ? (
                    <Button type="button" onClick={openCreate}>
                        <Plus className="mr-1 size-4" />
                        {t('admin.applications.newApplication')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('admin.applications.head')} />
            <h1 className="sr-only">{t('admin.applications.head')}</h1>

            {canShowConnectedApps ? (
                <Tabs
                    value="clients"
                    activationMode="manual"
                    className="mb-4 overflow-x-auto border-b"
                >
                    <TabsList
                        variant="line"
                        aria-label={t(
                            'settings.connectedApplications.tabsLabel',
                        )}
                    >
                        <TabsTrigger
                            value="account"
                            asChild
                            aria-controls={undefined}
                        >
                            <Link
                                href={connectedApplicationsIndex.url()}
                                onKeyDown={activateLinkedTabOnSpace}
                            >
                                <AppWindow className="size-4" aria-hidden />
                                {t(
                                    'settings.connectedApplications.tabs.account',
                                )}
                            </Link>
                        </TabsTrigger>
                        <TabsTrigger
                            value="clients"
                            asChild
                            aria-controls={undefined}
                        >
                            <Link
                                href={applicationsIndex.url()}
                                onKeyDown={activateLinkedTabOnSpace}
                            >
                                <KeyRound className="size-4" aria-hidden />
                                {t(
                                    'settings.connectedApplications.tabs.clients',
                                )}
                            </Link>
                        </TabsTrigger>
                    </TabsList>
                </Tabs>
            ) : null}

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={handleDrawerOpenChange}
            >
                <PageLayout
                    filters={
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'admin.applications.searchPlaceholder',
                            )}
                            filters={filterDefinitions}
                            values={{ registration_origin: registrationOrigin }}
                            onValuesChange={(values) =>
                                visitFilters({
                                    registration_origin:
                                        typeof values.registration_origin ===
                                        'string'
                                            ? values.registration_origin
                                            : null,
                                })
                            }
                            onClearAll={clearFilters}
                        />
                    }
                >
                    {plainTextSecret ? (
                        <Alert className="mb-4">
                            <AlertTitle>
                                {t('admin.applications.secretBanner.title')}
                            </AlertTitle>
                            <AlertDescription className="grid gap-3">
                                <p>
                                    {t(
                                        'admin.applications.secretBanner.description',
                                    )}
                                </p>
                                <div className="flex gap-2">
                                    <Input
                                        value={plainTextSecret}
                                        readOnly
                                        aria-label={t(
                                            'admin.applications.secretBanner.title',
                                        )}
                                    />
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => copy(plainTextSecret)}
                                    >
                                        {t('common.copy')}
                                    </Button>
                                </div>
                            </AlertDescription>
                        </Alert>
                    ) : null}

                    {isListEmpty && hasActiveFilters ? (
                        <FilterBarNoResults onClearAll={clearFilters} />
                    ) : isListEmpty ? (
                        <PageEmptyState
                            icon={AppWindow}
                            title={t('admin.applications.empty.title')}
                            description={t(
                                'admin.applications.empty.description',
                            )}
                            action={
                                canManageApplications ? (
                                    <Button type="button" onClick={openCreate}>
                                        <Plus className="size-4" />
                                        {t('admin.applications.empty.cta')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={applications.data}
                            getRowId={(application) => application.id}
                            sort={{ id: sort, direction }}
                            onSortChange={changeSort}
                            pagination={applications}
                            onRowClick={openEdit}
                            getRowProps={(application) => ({
                                className: application.can_update
                                    ? 'cursor-pointer'
                                    : undefined,
                            })}
                        />
                    )}
                </PageLayout>

                <ApplicationFormDrawer
                    editing={editing}
                    registrationOrigin={registrationOrigin}
                    open={drawerOpen}
                    readOnly={
                        editing ? !editing.can_update : !canManageApplications
                    }
                    onCancel={() => handleDrawerOpenChange(false)}
                    onSuccess={() => {
                        setDrawerOpen(false);
                        setEditing(null);
                    }}
                />
            </Drawer>
        </AppLayout>
    );
}
