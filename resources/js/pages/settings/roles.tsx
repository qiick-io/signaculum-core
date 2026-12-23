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

type RoleRow = {
    id: number;
    name: string;
    guard_name: string;
    is_system: boolean;
    organisation_id: string | null;
    organisation_name: string | null;
    permissions_count: number;
    permissions: string[];
};

/**
 * Access → Roles: read-only catalogue. Assignment stays on Users and Groups.
 */
export default function RolesSettingsPage({
    roles: rolesProp,
}: {
    roles: LaravelPaginated<RoleRow> | Paginated<RoleRow>;
}) {
    const { t } = useTranslation();
    const roles = normalizePaginated(rolesProp);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () =>
            settingsBreadcrumbs(
                t('settingsNavigation.items.roles'),
                '/settings/roles',
                t('settings.layout.title'),
                editProfile(),
            ),
        [t],
    );

    const columns: ColumnDef<RoleRow>[] = [
        {
            id: 'name',
            header: t('settings.roles.columns.name'),
            meta: { cellClassName: 'font-medium' },
            cell: ({ row }) => (
                <span className="inline-flex items-center gap-2">
                    <span className="font-mono text-sm">
                        {row.original.name}
                    </span>
                    {row.original.is_system ? (
                        <Badge variant="muted">
                            {t('settings.roles.systemBadge')}
                        </Badge>
                    ) : null}
                </span>
            ),
        },
        {
            id: 'organisation',
            header: t('settings.roles.columns.organisation'),
            cell: ({ row }) =>
                row.original.organisation_name ??
                (row.original.organisation_id
                    ? t('settings.roles.deletedOrganisation')
                    : t('common.instanceWide')),
        },
        {
            id: 'permissions',
            header: t('settings.roles.columns.permissions'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right text-muted-foreground tabular-nums',
            },
            cell: ({ row }) => row.original.permissions_count,
        },
        {
            id: 'permission_names',
            header: t('settings.roles.columns.permissionNames'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.permissions.map((permission) => (
                        <Badge key={permission} variant="secondary">
                            {permission}
                        </Badge>
                    ))}
                </div>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settingsNavigation.items.roles')} />

            <h1 className="sr-only">{t('settingsNavigation.items.roles')}</h1>

            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.roles')}
                    description={t('settings.roles.description')}
                />
                <PageLayout className="p-0">
                    <DataTable
                        columns={columns}
                        data={roles.data ?? []}
                        getRowId={(role) => String(role.id)}
                        pagination={roles}
                        emptyState={
                            <span className="text-muted-foreground">
                                {t('settings.roles.empty')}
                            </span>
                        }
                    />
                </PageLayout>
            </SettingsLayout>
        </AppLayout>
    );
}
