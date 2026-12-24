import type { ColumnDef } from '@tanstack/react-table';
import { Head } from '@inertiajs/react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/app-layout';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import type { BreadcrumbItem, Paginated } from '@/types';

type PermissionRow = {
    id: number;
    name: string;
    guard_name: string;
    resource: string | null;
    roles: string[];
};

/**
 * Access → Permissions: read-only catalogue of synced permissions.
 */
export default function PermissionsSettingsPage({
    permissions: permissionsProp,
}: {
    permissions: LaravelPaginated<PermissionRow> | Paginated<PermissionRow>;
}) {
    const { t } = useTranslation();
    const permissions = normalizePaginated(permissionsProp);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () =>
            settingsBreadcrumbs(
                t('settingsNavigation.items.permissions'),
                '/settings/permissions',
                t('settings.layout.title'),
                editProfile(),
            ),
        [t],
    );

    const columns: ColumnDef<PermissionRow>[] = [
        {
            id: 'name',
            header: t('settings.permissions.columns.name'),
            meta: { cellClassName: 'font-mono text-sm' },
            cell: ({ row }) => row.original.name,
        },
        {
            id: 'resource',
            header: t('settings.permissions.columns.resource'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) => row.original.resource ?? '—',
        },
        {
            id: 'roles',
            header: t('settings.permissions.columns.roles'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.roles.map((role) => (
                        <Badge key={role} variant="secondary">
                            {role}
                        </Badge>
                    ))}
                </div>
            ),
        },
        {
            id: 'guard',
            header: t('settings.permissions.columns.guard'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) => row.original.guard_name,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settingsNavigation.items.permissions')} />

            <h1 className="sr-only">
                {t('settingsNavigation.items.permissions')}
            </h1>

            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.permissions')}
                    description={t('settings.permissions.description')}
                />
                <PageLayout className="p-0">
                    <DataTable
                        columns={columns}
                        data={permissions.data ?? []}
                        getRowId={(permission) => String(permission.id)}
                        pagination={permissions}
                        emptyState={
                            <span className="text-muted-foreground">
                                {t('settings.permissions.empty')}
                            </span>
                        }
                    />
                </PageLayout>
            </SettingsLayout>
        </AppLayout>
    );
}
