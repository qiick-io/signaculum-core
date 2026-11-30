import type { ColumnDef } from '@tanstack/react-table';
import { Head, router } from '@inertiajs/react';
import {
    Pencil,
    Plus,
    RotateCcw,
    SearchX,
    Trash2,
    UsersRound,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    ActionsOverflow,
    type OverflowActionDefinition,
} from '@/components/admin/actions-overflow';
import { DataTable } from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar } from '@/components/admin/filter-bar';
import { GroupFormDrawer } from '@/components/admin/group-form-drawer';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { EmptyStatus } from '@/components/empty-status';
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
import { listPerPageQuery } from '@/lib/list-per-page';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import {
    destroy as destroyGroup,
    forceDestroy,
    index as groupsIndex,
    restore as restoreGroup,
} from '@/routes/admin/groups';
import type {
    AdminGroupRow,
    AdminRoleOption,
    AdminUserRef,
    BreadcrumbItem,
    Paginated,
} from '@/types';

type PendingGroupAction =
    | { type: 'delete'; group: AdminGroupRow }
    | { type: 'forceDelete'; group: AdminGroupRow }
    | null;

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
    filters = {},
    roles = [],
    users = [],
}: {
    groups: LaravelPaginated<AdminGroupRow> | Paginated<AdminGroupRow>;
    filters?: Filters;
    roles?: AdminRoleOption[];
    users?: AdminUserRef[];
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
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<AdminGroupRow | null>(null);
    const [pendingAction, setPendingAction] =
        useState<PendingGroupAction>(null);
    const [isConfirming, setIsConfirming] = useState(false);

    const canCreate = can(PermissionEnum.CanCreateGroups);
    const canEdit = can(PermissionEnum.CanEditGroups);
    const canDelete = can(PermissionEnum.CanDeleteGroups);
    const canRestore = can(PermissionEnum.CanRestoreGroups);
    const canForceDelete = can(PermissionEnum.CanForceDeleteGroups);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [{ title: t('admin.groups.title'), href: groupsIndex.url() }],
        [t],
    );

    const visitFilters = useFilterBarVisit({ only: ['groups', 'filters'] });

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
    };

    const openEdit = (group: AdminGroupRow): void => {
        if (isTrashed || !canEdit) {
            return;
        }

        setEditing(group);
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

    const hasActiveFilters = search.trim() !== '' || isTrashed;
    const isListEmpty = groups.data.length === 0;
    const hideListChrome = isListEmpty && !hasActiveFilters;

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
                setPendingAction({ type: 'delete', group });

                return;
            }

            if (key === 'forceDelete') {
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

    const confirmPendingAction = (): void => {
        if (pendingAction === null) {
            return;
        }

        setIsConfirming(true);

        const finish = {
            preserveScroll: true,
            onFinish: () => {
                setIsConfirming(false);
                setPendingAction(null);
            },
        };

        if (pendingAction.type === 'forceDelete') {
            router.delete(forceDestroy.url(pendingAction.group.id), finish);

            return;
        }

        router.delete(destroyGroup.url(pendingAction.group.id), finish);
    };

    const columns: ColumnDef<AdminGroupRow>[] = [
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
                                size="icon-sm"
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
                        hideListChrome ? undefined : (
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
                                // Clear all: every filter back to its default and the search emptied in ONE visit.
                                onClearAll={() => {
                                    setSearch('');
                                    visitFilters({
                                        ...filterValuesToParams(
                                            filterDefinitions,
                                            defaultFilterValues(
                                                filterDefinitions,
                                            ),
                                        ),
                                        search: null,
                                    });
                                }}
                            />
                        )
                    }
                >
                    {isListEmpty ? (
                        <PageEmptyState
                            icon={hasActiveFilters ? SearchX : UsersRound}
                            title={
                                <EmptyStatus>
                                    {hasActiveFilters
                                        ? t('admin.groups.empty.filteredTitle')
                                        : t('admin.groups.empty.title')}
                                </EmptyStatus>
                            }
                            description={
                                hasActiveFilters
                                    ? t(
                                          'admin.groups.empty.filteredDescription',
                                      )
                                    : t('admin.groups.empty.description')
                            }
                            action={
                                hasActiveFilters ? (
                                    <Button
                                        type="button"
                                        onClick={() => {
                                            setSearch('');
                                            visitFilters({
                                                search: null,
                                                trashed: null,
                                            });
                                        }}
                                    >
                                        {t('common.clearFilters')}
                                    </Button>
                                ) : canCreate ? (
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
                            getRowId={(group) => String(group.id)}
                            sort={{ id: sort, direction }}
                            onSortChange={changeSort}
                            pagination={groups}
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
                    users={users}
                    onCancel={() => handleDrawerOpenChange(false)}
                    onSuccess={() => {
                        setDrawerOpen(false);
                        setEditing(null);
                    }}
                />
            </Drawer>

            <ConfirmDestructiveDialog
                open={pendingAction?.type === 'delete'}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingAction(null);
                    }
                }}
                title={t('admin.groups.confirm.deleteTitle', {
                    name: pendingAction?.group.name ?? '',
                })}
                description={t('admin.groups.confirm.deleteDescription')}
                confirmLabel={t('admin.groups.actions.delete')}
                confirming={isConfirming}
                onConfirm={confirmPendingAction}
            />

            <ConfirmDestructiveDialog
                open={pendingAction?.type === 'forceDelete'}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingAction(null);
                    }
                }}
                title={t('admin.groups.confirm.forceDeleteTitle', {
                    name: pendingAction?.group.name ?? '',
                })}
                description={t('admin.groups.confirm.forceDeleteDescription')}
                confirmLabel={t('admin.groups.actions.forceDelete')}
                confirming={isConfirming}
                onConfirm={confirmPendingAction}
            />
        </AppLayout>
    );
}
