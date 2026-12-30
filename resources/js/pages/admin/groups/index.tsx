import type { ColumnDef, RowSelectionState } from '@tanstack/react-table';
import { Head, router } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2, UsersRound } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    ActionsOverflow,
    type OverflowActionDefinition,
} from '@/components/admin/actions-overflow';
import {
    DataTable,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { GroupFormDrawer } from '@/components/admin/group-form-drawer';
import type { OrganisationOption } from '@/components/admin/organisation-field';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import {
    defaultFilterValues,
    filterValuesToParams,
    parseFilterValues,
} from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { firstInertiaError } from '@/lib/first-inertia-error';
import { listPerPageQuery } from '@/lib/list-per-page';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import {
    bulk as bulkGroups,
    destroy as destroyGroup,
    forceDestroy,
    index as groupsIndex,
    restore as restoreGroup,
} from '@/routes/admin/groups';
import type {
    AdminGroupRow,
    AdminRoleOption,
    BreadcrumbItem,
    Paginated,
} from '@/types';

type PendingGroupAction =
    | { type: 'delete'; group: AdminGroupRow }
    | { type: 'forceDelete'; group: AdminGroupRow }
    | null;

type PendingBulkGroupAction = 'restore' | 'force_delete' | null;

type GroupSortField = 'name' | 'created_at' | 'updated_at';
type GroupSortDirection = 'asc' | 'desc';

const GROUP_SORT_FIELDS: GroupSortField[] = [
    'name',
    'created_at',
    'updated_at',
];

function isGroupSortField(value: string): value is GroupSortField {
    return (GROUP_SORT_FIELDS as string[]).includes(value);
}

/** Keep the group drawer's shareable link in sync with the current list filters. */
function syncEditLink(group: AdminGroupRow | null): void {
    const url = new URL(window.location.href);

    if (group) {
        url.searchParams.set('edit', group.id);
    } else {
        url.searchParams.delete('edit');
    }

    if (url.href !== window.location.href) {
        router.replace({
            url: url.href,
            props: (props) => ({ ...props, editingGroup: group }),
            preserveScroll: true,
            preserveState: true,
        });
    }
}

type Filters = {
    search?: string;
    trashed?: boolean;
    sort?: GroupSortField;
    direction?: GroupSortDirection;
};

/**
 * Admin → Groups: list with search, trash filter, sort, pagination and a
 * create/edit drawer. Filters use the shared FilterBar (app-ui list-page rule).
 */
export default function AdminGroupsIndex({
    groups: groupsProp,
    editingGroup = null,
    filters = {},
    roles = [],
    organisations = [],
    hasInstanceAccess = false,
}: {
    groups: LaravelPaginated<AdminGroupRow> | Paginated<AdminGroupRow>;
    editingGroup?: AdminGroupRow | null;
    filters?: Filters;
    roles?: AdminRoleOption[];
    organisations?: OrganisationOption[];
    hasInstanceAccess?: boolean;
}) {
    const groups = normalizePaginated(groupsProp);
    const { t } = useTranslation();
    const { can } = useCan();

    const filterDefinitions = useMemo<FilterDefinition[]>(
        () => [
            {
                key: 'trashed',
                label: t('admin.groups.status.trashed'),
                type: 'boolean',
                queryValue: '1',
            },
        ],
        [t],
    );

    const [search, setSearch] = useState(filters.search ?? '');
    const [sort, setSort] = useState<GroupSortField>(filters.sort ?? 'name');
    const [direction, setDirection] = useState<GroupSortDirection>(
        filters.direction ?? 'asc',
    );
    const [drawerOpen, setDrawerOpen] = useState(editingGroup !== null);
    const [editing, setEditing] = useState(editingGroup);
    const [pendingAction, setPendingAction] =
        useState<PendingGroupAction>(null);
    const [pendingBulkAction, setPendingBulkAction] =
        useState<PendingBulkGroupAction>(null);
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const [isConfirming, setIsConfirming] = useState(false);
    const [confirmError, setConfirmError] = useState<string | null>(null);
    const [pendingBulkForceIds, setPendingBulkForceIds] = useState<string[]>(
        [],
    );
    const selectedIds = useMemo(
        () => Object.keys(rowSelection).filter((id) => rowSelection[id]),
        [rowSelection],
    );

    const canCreate = can(PermissionEnum.CanCreateGroups);
    const canEdit = can(PermissionEnum.CanEditGroups);
    const canDelete = can(PermissionEnum.CanDeleteGroups);
    const canRestore = can(PermissionEnum.CanRestoreGroups);
    const canForceDelete = can(PermissionEnum.CanForceDeleteGroups);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [{ title: t('admin.groups.title'), href: groupsIndex.url() }],
        [t],
    );

    const visitFilters = useFilterBarVisit({
        only: ['groups', 'filters'],
        onSuccess: () => setRowSelection({}),
    });

    useEffect(() => {
        setSearch(filters.search ?? '');
        setSort(filters.sort ?? 'name');
        setDirection(filters.direction ?? 'asc');
    }, [filters.search, filters.sort, filters.direction]);

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visitFilters({ search: value || null });
        },
        [visitFilters],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const filterValues = useMemo<FilterValues>(
        () =>
            parseFilterValues(
                filterDefinitions,
                new URLSearchParams(
                    typeof window === 'undefined' ? '' : window.location.search,
                ),
            ),
        [filterDefinitions, filters.trashed],
    );

    const isTrashed = filterValues.trashed === true;

    useEffect(() => {
        setRowSelection({});
    }, [isTrashed]);

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextSort = overrides.sort ?? sort;
            const nextDirection = overrides.direction ?? direction;

            router.get(
                groupsIndex.url({
                    query: {
                        search: search || undefined,
                        trashed: isTrashed ? 1 : undefined,
                        sort: nextSort,
                        direction: nextDirection,
                        per_page: listPerPageQuery(groups.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [direction, groups.per_page, isTrashed, search, sort],
    );

    const openCreate = (): void => {
        setEditing(null);
        setDrawerOpen(true);
        syncEditLink(null);
    };

    const openEdit = (group: AdminGroupRow): void => {
        if (isTrashed || !canEdit) {
            return;
        }

        setEditing(group);
        setDrawerOpen(true);
        syncEditLink(group);
    };

    const handleDrawerOpenChange = (open: boolean): void => {
        if (open) {
            setDrawerOpen(true);

            return;
        }

        setDrawerOpen(false);
        setEditing(null);
        syncEditLink(null);
    };

    const hasActiveFilters = search.trim() !== '' || isTrashed;
    // Every filter back to its default and the search emptied in ONE visit (the bar's Clear all
    // and the no results state).
    const clearAllFilters = (): void => {
        setSearch('');
        visitFilters({
            ...filterValuesToParams(
                filterDefinitions,
                defaultFilterValues(filterDefinitions),
            ),
            search: null,
        });
    };
    const isListEmpty = groups.data.length === 0;

    const changeSort = (nextSort: DataTableSort): void => {
        if (!isGroupSortField(nextSort.id)) {
            return;
        }

        setSort(nextSort.id);
        setDirection(nextSort.direction);
        visit({ sort: nextSort.id, direction: nextSort.direction });
    };

    const rowActionsFor = useCallback((): OverflowActionDefinition[] => {
        if (isTrashed) {
            const actions: OverflowActionDefinition[] = [];

            if (canRestore) {
                actions.push({
                    key: 'restore',
                    label: t('admin.groups.actions.restore'),
                    icon: RotateCcw,
                });
            }

            if (canForceDelete) {
                actions.push({
                    key: 'forceDelete',
                    label: t('admin.groups.actions.forceDelete'),
                    icon: Trash2,
                    destructive: true,
                });
            }

            return actions;
        }

        if (!canDelete) {
            return [];
        }

        return [
            {
                key: 'delete',
                label: t('admin.groups.actions.delete'),
                icon: Trash2,
                destructive: true,
            },
        ];
    }, [canDelete, canForceDelete, canRestore, isTrashed, t]);

    const handleRowAction = useCallback(
        (group: AdminGroupRow, key: string): void => {
            if (key === 'delete') {
                setConfirmError(null);
                setPendingAction({ type: 'delete', group });

                return;
            }

            if (key === 'forceDelete') {
                setConfirmError(null);
                setPendingAction({ type: 'forceDelete', group });

                return;
            }

            if (key === 'restore') {
                router.post(
                    restoreGroup.url(group.id),
                    {},
                    { preserveScroll: true },
                );
            }
        },
        [],
    );

    const readTypedConfirmation = (): string => {
        const field = document.querySelector<HTMLInputElement>(
            '[data-test="confirm-destructive-typed"]',
        );

        return field?.value ?? '';
    };

    const keepFailureInDialog = (): false => {
        // Returning false skips Inertia's finish callback, so clear confirming here
        // or Cancel / Escape stay blocked by the pending-dismiss guard.
        setIsConfirming(false);
        setConfirmError(t('admin.groups.confirm.actionFailed'));

        return false;
    };

    const confirmVisitOptions = {
        preserveScroll: true,
        onFinish: () => setIsConfirming(false),
        onError: (errors: Record<string, string | undefined>) => {
            setConfirmError(
                firstInertiaError(
                    errors,
                    t('admin.groups.confirm.actionFailed'),
                ),
            );
        },
        onHttpException: keepFailureInDialog,
        onNetworkError: keepFailureInDialog,
    };

    const confirmPendingAction = (): void => {
        if (pendingAction === null) {
            return;
        }

        setConfirmError(null);
        setIsConfirming(true);

        if (pendingAction.type === 'forceDelete') {
            router.delete(forceDestroy.url(pendingAction.group.id), {
                ...confirmVisitOptions,
                data: { confirmation: readTypedConfirmation() },
                onSuccess: () => {
                    setPendingAction(null);
                    setConfirmError(null);
                },
            });

            return;
        }

        router.delete(destroyGroup.url(pendingAction.group.id), {
            ...confirmVisitOptions,
            onSuccess: () => {
                setPendingAction(null);
                setConfirmError(null);
            },
        });
    };

    const openBulkForceDelete = (): void => {
        if (selectedIds.length === 0) {
            return;
        }

        setConfirmError(null);
        setPendingBulkForceIds(selectedIds);
        setPendingBulkAction('force_delete');
    };

    const confirmBulkForceDelete = (): void => {
        if (pendingBulkForceIds.length === 0) {
            return;
        }

        setConfirmError(null);
        setIsConfirming(true);
        router.post(
            bulkGroups.url(),
            {
                ids: pendingBulkForceIds,
                action: 'force_delete',
                confirmation: readTypedConfirmation(),
            },
            {
                ...confirmVisitOptions,
                onSuccess: () => {
                    setRowSelection({});
                    setPendingBulkForceIds([]);
                    setPendingBulkAction(null);
                    setConfirmError(null);
                },
            },
        );
    };

    const columns: ColumnDef<AdminGroupRow>[] = [
        ...(isTrashed && canForceDelete
            ? [
                  dataTableSelectColumn<AdminGroupRow>({
                      selectAllLabel: t('admin.groups.selectAll'),
                      getRowLabel: (group) =>
                          t('admin.groups.selectRow', { name: group.name }),
                  }),
              ]
            : []),
        {
            accessorKey: 'name',
            enableSorting: true,
            meta: { cellClassName: 'max-w-[14rem] font-medium' },
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('admin.groups.columns.name')}
                />
            ),
            cell: ({ row }) => <TruncatedText text={row.original.name} />,
        },
        {
            id: 'description',
            enableSorting: false,
            meta: { cellClassName: 'max-w-[16rem] text-muted-foreground' },
            header: t('admin.groups.columns.description'),
            cell: ({ row }) =>
                row.original.description ? (
                    <TruncatedText text={row.original.description} />
                ) : (
                    <span className="text-muted-foreground">—</span>
                ),
        },
        {
            id: 'members',
            header: t('admin.groups.columns.members'),
            cell: ({ row }) => row.original.users_count,
        },
        {
            id: 'roles',
            header: t('admin.groups.columns.roles'),
            cell: ({ row }) => row.original.roles_count,
        },
        {
            id: 'actions',
            header: t('admin.groups.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => {
                const actions = rowActionsFor();
                const showEdit = !isTrashed && canEdit;

                if (!showEdit && actions.length === 0) {
                    return null;
                }

                return (
                    <ButtonGroup
                        aria-label={t('admin.groups.columns.actions')}
                        className="ml-auto"
                    >
                        {showEdit ? (
                            <HeaderIconButton
                                type="button"
                                variant="outline"
                                size="icon"
                                label={t('admin.groups.actions.edit')}
                                onClick={() => openEdit(row.original)}
                            >
                                <Pencil className="size-3.5" />
                            </HeaderIconButton>
                        ) : null}
                        {actions.length > 0 ? (
                            <ActionsOverflow
                                iconOnly
                                actions={actions}
                                onAction={(key) =>
                                    handleRowAction(row.original, key)
                                }
                            />
                        ) : null}
                    </ButtonGroup>
                );
            },
        },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                canCreate && !isTrashed ? (
                    <Button type="button" onClick={openCreate}>
                        <Plus className="mr-1 size-4" />
                        {t('admin.groups.newGroup')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('admin.groups.head')} />
            <h1 className="sr-only">{t('admin.groups.head')}</h1>

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={handleDrawerOpenChange}
            >
                <PageLayout
                    filters={
                        <FilterBar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'admin.groups.searchPlaceholder',
                            )}
                            filters={filterDefinitions}
                            values={filterValues}
                            onValuesChange={(next: FilterValues) =>
                                visitFilters(
                                    filterValuesToParams(
                                        filterDefinitions,
                                        next,
                                    ),
                                )
                            }
                            onClearAll={clearAllFilters}
                            selectedCount={selectedIds.length}
                            onClearSelection={() => setRowSelection({})}
                            bulkActions={
                                isTrashed && canForceDelete
                                    ? [
                                          {
                                              id: 'force-delete',
                                              label: t(
                                                  'confirmDestructive.deletePermanently',
                                              ),
                                              icon: Trash2,
                                              onSelect: openBulkForceDelete,
                                              isDestructive: true,
                                          },
                                      ]
                                    : undefined
                            }
                        />
                    }
                >
                    {isListEmpty && hasActiveFilters ? (
                        <FilterBarNoResults onClearAll={clearAllFilters} />
                    ) : isListEmpty ? (
                        <PageEmptyState
                            icon={UsersRound}
                            title={t('admin.groups.empty.title')}
                            description={t('admin.groups.empty.description')}
                            action={
                                canCreate ? (
                                    <Button type="button" onClick={openCreate}>
                                        <Plus className="size-4" />
                                        {t('admin.groups.empty.cta')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={groups.data}
                            getRowId={(group) => group.id}
                            sort={{ id: sort, direction }}
                            onSortChange={changeSort}
                            pagination={groups}
                            rowSelection={rowSelection}
                            onRowSelectionChange={setRowSelection}
                            onRowClick={
                                canEdit && !isTrashed ? openEdit : undefined
                            }
                        />
                    )}
                </PageLayout>

                <GroupFormDrawer
                    editing={editing}
                    open={drawerOpen}
                    readOnly={editing ? !canEdit : !canCreate}
                    roles={roles}
                    organisations={organisations}
                    hasInstanceAccess={hasInstanceAccess}
                    onCancel={() => handleDrawerOpenChange(false)}
                    onSuccess={() => handleDrawerOpenChange(false)}
                />
            </Drawer>

            <ConfirmDestructiveDialog
                open={pendingAction?.type === 'delete'}
                onOpenChange={(open) => {
                    if (!open && isConfirming) {
                        return;
                    }

                    if (!open) {
                        setPendingAction(null);
                        setConfirmError(null);
                    }
                }}
                title={t('admin.groups.confirm.deleteTitle', {
                    name: pendingAction?.group.name ?? '',
                })}
                description={t('admin.groups.confirm.deleteDescription')}
                confirmLabel={t('admin.groups.actions.delete')}
                confirming={isConfirming}
                error={confirmError}
                returnFocusTargetSelector="[data-test='groups-table-status']"
                onConfirm={confirmPendingAction}
            />

            <ConfirmDestructiveDialog
                open={pendingAction?.type === 'forceDelete'}
                onOpenChange={(open) => {
                    if (!open && isConfirming) {
                        return;
                    }

                    if (!open) {
                        setPendingAction(null);
                        setConfirmError(null);
                    }
                }}
                title={t('admin.groups.confirm.forceDeleteTitle', {
                    name: pendingAction?.group.name ?? '',
                })}
                description={t('admin.groups.confirm.forceDeleteDescription')}
                confirmLabel={t('confirmDestructive.deletePermanently')}
                typedConfirmation={pendingAction?.group.name}
                confirming={isConfirming}
                error={confirmError}
                returnFocusTargetSelector="[data-test='groups-table-status']"
                onConfirm={confirmPendingAction}
            />

            <ConfirmDestructiveDialog
                open={pendingBulkAction === 'force_delete'}
                onOpenChange={(open) => {
                    if (!open && isConfirming) {
                        return;
                    }

                    if (!open) {
                        setPendingBulkAction(null);
                        setPendingBulkForceIds([]);
                        setConfirmError(null);
                    }
                }}
                title={t('admin.groups.confirm.bulkForceDeleteTitle', {
                    count: pendingBulkForceIds.length,
                })}
                description={t(
                    'admin.groups.confirm.bulkForceDeleteDescription',
                )}
                confirmLabel={t('confirmDestructive.deletePermanently')}
                typedConfirmation={t('confirmDestructive.bulkForcePhrase', {
                    count: pendingBulkForceIds.length,
                })}
                confirming={isConfirming}
                error={confirmError}
                returnFocusTargetSelector="[data-test='groups-table-status']"
                onConfirm={confirmBulkForceDelete}
            />
            <p
                className="sr-only"
                data-test="groups-table-status"
                aria-live="polite"
                tabIndex={-1}
            >
                {t('admin.groups.tableStatus', { total: groups.data.length })}
            </p>
        </AppLayout>
    );
}
