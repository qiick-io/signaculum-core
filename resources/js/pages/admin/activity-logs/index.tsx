import type { ColumnDef } from '@tanstack/react-table';
import { Head, router, usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableExpandColumn,
} from '@/components/admin/data-table';
import { FilterBar } from '@/components/admin/filter-bar';
import { TruncatedText } from '@/components/admin/truncated-text';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import {
    defaultFilterValues,
    filterValuesToParams,
    parseFilterValues,
} from '@/lib/filter-bar';
import type {
    FilterDefinition,
    FilterOption,
    FilterValues,
} from '@/lib/filter-bar';
import { activityEventLabel } from '@/lib/activity-event-label';
import { formatDateTime } from '@/lib/format';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import {
    exportMethod as activityLogsExport,
    index as activityLogsIndex,
} from '@/routes/admin/activity-logs';
import type {
    AdminActivityLogRow,
    AdminUserRef,
    BreadcrumbItem,
    Paginated,
} from '@/types';

type Filters = {
    search?: string;
    user_ids?: number[];
    user_id?: number | null;
    event?: string;
    log_name?: string;
    date_from?: string;
    date_to?: string;
};

function userFilterOption(user: AdminUserRef): FilterOption {
    return { value: String(user.id), label: user.name || user.email };
}

/** Searches all users on the server; the page itself carries only the first ones. */
function loadUserOptions(search: string): Promise<FilterOption[]> {
    return new Promise((resolve) => {
        let options: FilterOption[] = [];

        router.reload({
            only: ['users'],
            data: { user_search: search },
            preserveUrl: true,
            onSuccess: (page) => {
                options = (page.props.users as AdminUserRef[]).map(
                    userFilterOption,
                );
            },
            onFinish: () => resolve(options),
        });
    });
}

function resolveInitialUserId(filters: Filters): string[] {
    if (Array.isArray(filters.user_ids) && filters.user_ids.length > 0) {
        return filters.user_ids.map(String);
    }

    if (filters.user_id) {
        return [String(filters.user_id)];
    }

    return [];
}

/**
 * Searchable activity log for instance admins with user, action, log and date
 * filters and expandable details. Filters use the shared FilterBar (app-ui
 * list-page rule).
 */
export default function AdminActivityLogsIndex({
    activityLogs: activityLogsProp,
    users: usersProp,
    events = [],
    logNames = ['default', 'auth', 'settings', 'ldap'],
    filters = {},
    exportRowLimit = 10000,
}: {
    activityLogs:
        | LaravelPaginated<AdminActivityLogRow>
        | Paginated<AdminActivityLogRow>;
    users: AdminUserRef[];
    events?: string[];
    logNames?: string[];
    filters?: Filters;
    exportRowLimit?: number;
}) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const activityLogs = normalizePaginated(activityLogsProp);
    const users = useMemo(() => usersProp ?? [], [usersProp]);
    const [search, setSearch] = useState(filters.search ?? '');
    const accountTimeZone = auth.user?.timezone;

    useEffect(() => {
        setSearch(filters.search ?? '');
    }, [filters.search]);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('activityLog.title'),
                href: activityLogsIndex.url(),
            },
        ],
        [t],
    );

    const visitFilters = useFilterBarVisit({
        only: ['activityLogs', 'filters', 'users', 'events', 'logNames'],
    });

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visitFilters({ search: value || null });
        },
        [visitFilters],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const formatDate = (value: string): string =>
        formatDateTime(value, undefined, undefined, accountTimeZone);

    const eventLabel = useCallback(
        (eventName: string | null | undefined): string =>
            activityEventLabel(t, eventName),
        [t],
    );

    const logNameLabel = useCallback(
        (name: string): string =>
            t(`activityLog.logs.${name}`, { defaultValue: name }),
        [t],
    );

    const filterDefinitions = useMemo<FilterDefinition[]>(
        () => [
            {
                key: 'user',
                param: 'user_ids',
                label: t('activityLog.columns.user'),
                type: 'multiSelect',
                options: users.map(userFilterOption),
                loadOptions: loadUserOptions,
            },
            {
                key: 'event',
                label: t('activityLog.columns.action'),
                type: 'select',
                options: events.map((eventName) => ({
                    value: eventName,
                    label: eventLabel(eventName),
                })),
            },
            {
                key: 'log_name',
                label: t('activityLog.logName'),
                type: 'select',
                options: logNames.map((name) => ({
                    value: name,
                    label: logNameLabel(name),
                })),
            },
            {
                key: 'date',
                label: t('activityLog.columns.date'),
                type: 'dateRange',
            },
        ],
        [eventLabel, events, logNameLabel, logNames, t, users],
    );

    const filterValues = useMemo<FilterValues>(() => {
        const query = new URLSearchParams(
            typeof window === 'undefined' ? '' : window.location.search,
        );
        const values = parseFilterValues(filterDefinitions, query);
        const userIds = resolveInitialUserId(filters);

        if (userIds.length > 0) {
            values.user = userIds;
        }

        if (filters.event) {
            values.event = filters.event;
        }

        if (filters.log_name) {
            values.log_name = filters.log_name;
        }

        if (filters.date_from || filters.date_to) {
            values.date = {
                from: filters.date_from ?? '',
                to: filters.date_to ?? '',
            };
        }

        return values;
    }, [filterDefinitions, filters]);

    const renderChanges = (row: AdminActivityLogRow): string => {
        const hasChanges = row.changes && Object.keys(row.changes).length > 0;
        const meta = row.properties?.meta ?? {};
        const hasMeta = Object.keys(meta).length > 0;

        if (!hasChanges && !hasMeta) {
            return t('activityLog.noChanges');
        }

        if (hasChanges && hasMeta) {
            return JSON.stringify({ changes: row.changes, meta }, null, 2);
        }

        return JSON.stringify(hasChanges ? row.changes : meta, null, 2);
    };

    const columns: ColumnDef<AdminActivityLogRow>[] = [
        {
            ...dataTableExpandColumn<AdminActivityLogRow>({
                expandLabel: t('activityLog.expand'),
                collapseLabel: t('activityLog.collapse'),
            }),
            header: () => (
                <span className="sr-only">{t('activityLog.details')}</span>
            ),
        } as ColumnDef<AdminActivityLogRow>,
        {
            id: 'created_at',
            header: t('activityLog.columns.date'),
            meta: { cellClassName: 'text-sm whitespace-nowrap tabular-nums' },
            cell: ({ row }) => formatDate(row.original.created_at),
        },
        {
            id: 'user',
            header: t('activityLog.columns.user'),
            cell: ({ row }) =>
                row.original.causer ? (
                    <div className="text-sm">
                        <div>{row.original.causer.name}</div>
                        <div className="text-xs text-muted-foreground">
                            {row.original.causer.email}
                        </div>
                    </div>
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {t('activityLog.system')}
                    </span>
                ),
        },
        {
            id: 'action',
            header: t('activityLog.columns.action'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {eventLabel(row.original.event)}
                </Badge>
            ),
        },
        {
            id: 'description',
            header: t('activityLog.columns.description'),
            meta: { cellClassName: 'max-w-xs text-sm' },
            cell: ({ row }) => {
                const { description, event, log_name } = row.original;

                if (
                    event &&
                    log_name === 'settings' &&
                    description === `settings.${event}`
                ) {
                    return (
                        <TruncatedText
                            text={t(
                                `activityLog.descriptions.settings.${event}`,
                                { defaultValue: eventLabel(event) },
                            )}
                        />
                    );
                }

                return (
                    <TruncatedText
                        text={
                            description === event
                                ? eventLabel(event)
                                : description || '—'
                        }
                    />
                );
            },
        },
        {
            id: 'subject',
            header: t('activityLog.columns.subject'),
            meta: { cellClassName: 'text-sm' },
            cell: ({ row }) =>
                row.original.subject ? (
                    <>
                        {row.original.subject.type} {row.original.subject.label}
                    </>
                ) : (
                    '—'
                ),
        },
    ];

    const exportHref = useCallback(
        (format: 'csv' | 'json') =>
            activityLogsExport.url({
                query: {
                    format,
                    search: search || undefined,
                    user_ids:
                        Array.isArray(filters.user_ids) &&
                        filters.user_ids.length > 0
                            ? filters.user_ids.join(',')
                            : filters.user_id
                              ? String(filters.user_id)
                              : undefined,
                    event: filters.event || undefined,
                    log_name: filters.log_name || undefined,
                    date_from: filters.date_from || undefined,
                    date_to: filters.date_to || undefined,
                },
            }),
        [filters, search],
    );

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button type="button" variant="outline" size="sm">
                            <Download className="size-3.5" />
                            {t('common.export')}
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>
                            {t('activityLog.exportHint', {
                                limit: exportRowLimit,
                            })}
                        </DropdownMenuLabel>
                        <DropdownMenuItem asChild>
                            <a href={exportHref('json')}>
                                {t('activityLog.exportJson')}
                            </a>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <a href={exportHref('csv')}>
                                {t('activityLog.exportCsv')}
                            </a>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            }
        >
            <Head title={t('activityLog.title')} />

            <h1 className="sr-only">{t('activityLog.title')}</h1>

            <PageLayout
                filters={
                    <FilterBar
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('activityLog.searchPlaceholder')}
                        filters={filterDefinitions}
                        values={filterValues}
                        onValuesChange={(next: FilterValues) => {
                            const params = filterValuesToParams(
                                filterDefinitions,
                                next,
                            );
                            const dateValue = next.date;

                            if (
                                typeof dateValue === 'object' &&
                                !Array.isArray(dateValue) &&
                                dateValue !== null
                            ) {
                                params.date_from = dateValue.from || null;
                                params.date_to = dateValue.to || null;
                            } else {
                                params.date_from = null;
                                params.date_to = null;
                            }

                            delete params.date;
                            visitFilters(params);
                        }}
                        // Clear all: every filter back to its default and the search emptied in ONE visit.
                        onClearAll={() => {
                            setSearch('');
                            visitFilters({
                                ...filterValuesToParams(
                                    filterDefinitions,
                                    defaultFilterValues(filterDefinitions),
                                ),
                                search: null,
                                date_from: null,
                                date_to: null,
                            });
                        }}
                    />
                }
            >
                <DataTable
                    columns={columns}
                    data={activityLogs.data ?? []}
                    getRowId={(row) => String(row.id)}
                    pagination={activityLogs}
                    renderExpandedRow={(row) => (
                        <div className="space-y-3 py-2">
                            <div className="grid gap-2 text-sm sm:grid-cols-2">
                                <div>
                                    <span className="text-muted-foreground">
                                        {t('activityLog.logName')}:
                                    </span>{' '}
                                    {logNameLabel(row.log_name ?? 'default')}
                                </div>
                                <div>
                                    <span className="text-muted-foreground">
                                        {t('activityLog.ipAddress')}:
                                    </span>{' '}
                                    {row.properties.ip ?? '—'}
                                </div>
                            </div>
                            <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs">
                                {renderChanges(row)}
                            </pre>
                        </div>
                    )}
                    emptyState={
                        <span className="text-muted-foreground">
                            {t('activityLog.empty')}
                        </span>
                    }
                />
            </PageLayout>
        </AppLayout>
    );
}
