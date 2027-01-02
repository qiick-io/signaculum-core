import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppWindow, KeyRound, Unplug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { TruncatedText } from '@/components/admin/truncated-text';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import {
    CursorPaginationFooter,
    type CursorPaginationState,
} from '@/components/layout/cursor-pagination-footer';
import { Badge } from '@/components/ui/badge';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import { activateLinkedTabOnSpace } from '@/lib/connected-apps-tab';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import { formatRelativeTime } from '@/lib/relative-time';
import { index as adminApplications } from '@/routes/admin/applications';
import {
    destroy,
    index as connectedApplicationsIndex,
} from '@/routes/connected-applications';
import type { BreadcrumbItem, ConnectedApplication } from '@/types';

/**
 * Settings → Connected apps: applications that can sign this user in without asking,
 * with "Remove access". Same table pattern as Sessions (app-ui `list-page.md`).
 */
export default function ConnectedApplications({
    applications,
    pagination,
}: {
    applications: ConnectedApplication[];
    pagination: CursorPaginationState;
}) {
    const { t } = useTranslation();
    const { locale } = usePage().props;
    const { can } = useCan();
    const canManageClients = can(PermissionEnum.CanShowApplications);
    const [applicationToRevoke, setApplicationToRevoke] =
        useState<ConnectedApplication | null>(null);
    const [isConfirming, setIsConfirming] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = settingsBreadcrumbs(
        t('settings.connectedApplications.breadcrumb'),
        connectedApplicationsIndex(),
        t('settings.layout.title'),
        editProfile(),
    );

    const confirmRevoke = () => {
        if (!applicationToRevoke) {
            return;
        }

        setIsConfirming(true);
        router.visit(destroy(applicationToRevoke.clientId), {
            preserveScroll: true,
            onFinish: () => {
                setIsConfirming(false);
                setApplicationToRevoke(null);
            },
        });
    };

    const columns: ColumnDef<ConnectedApplication>[] = [
        {
            id: 'name',
            header: t('settings.connectedApplications.columns.application'),
            cell: ({ row }) => (
                <div className="flex items-center gap-2">
                    <AppWindow
                        className="size-4 shrink-0 text-muted-foreground"
                        aria-hidden
                    />
                    <TruncatedText
                        className="font-medium"
                        text={row.original.name}
                    />
                </div>
            ),
        },
        {
            id: 'access',
            header: t('settings.connectedApplications.columns.access'),
            cell: ({ row }) => (
                <div className="flex gap-1">
                    {row.original.scopes.map((scope) => (
                        <Badge key={scope} variant="outline">
                            {scope}
                        </Badge>
                    ))}
                </div>
            ),
        },
        {
            id: 'last-sign-in',
            header: t('settings.connectedApplications.columns.lastSignIn'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) =>
                formatRelativeTime(row.original.lastAuthorizedAt, locale),
        },
        {
            id: 'actions',
            header: t('common.actions'),
            size: 40,
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row }) => (
                <DataTableRowActions label={t('common.actions')}>
                    <HeaderIconButton
                        size="icon-sm"
                        label={t('settings.connectedApplications.removeAccess')}
                        onClick={() => setApplicationToRevoke(row.original)}
                    >
                        <Unplug />
                    </HeaderIconButton>
                </DataTableRowActions>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.connectedApplications.head')} />

            <h1 className="sr-only">
                {t('settings.connectedApplications.head')}
            </h1>

            <SettingsLayout wide>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={t('settings.connectedApplications.title')}
                        description={t(
                            'settings.connectedApplications.description',
                        )}
                    />
                    {canManageClients ? (
                        <Tabs
                            value="account"
                            activationMode="manual"
                            className="overflow-x-auto border-b"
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
                                        <AppWindow
                                            className="size-4"
                                            aria-hidden
                                        />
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
                                        href={adminApplications.url()}
                                        onKeyDown={activateLinkedTabOnSpace}
                                    >
                                        <KeyRound
                                            className="size-4"
                                            aria-hidden
                                        />
                                        {t(
                                            'settings.connectedApplications.tabs.clients',
                                        )}
                                    </Link>
                                </TabsTrigger>
                            </TabsList>
                        </Tabs>
                    ) : null}

                    {applications.length === 0 ? (
                        <PageEmptyState
                            compact
                            icon={AppWindow}
                            title={t(
                                'settings.connectedApplications.emptyTitle',
                            )}
                            description={t(
                                'settings.connectedApplications.emptyDescription',
                            )}
                        />
                    ) : (
                        <DataTable
                            data={applications}
                            columns={columns}
                            getRowId={(record) => record.clientId}
                            columnPinning={{
                                left: ['name'],
                                right: ['actions'],
                            }}
                        />
                    )}
                    <CursorPaginationFooter
                        pagination={pagination}
                        count={applications.length}
                    />
                </div>

                <ConfirmDestructiveDialog
                    open={applicationToRevoke !== null}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setApplicationToRevoke(null);
                        }
                    }}
                    title={t('settings.connectedApplications.confirm.title', {
                        name: applicationToRevoke?.name ?? '',
                    })}
                    description={t(
                        'settings.connectedApplications.confirm.description',
                    )}
                    confirmLabel={t(
                        'settings.connectedApplications.removeAccess',
                    )}
                    confirming={isConfirming}
                    onConfirm={confirmRevoke}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
