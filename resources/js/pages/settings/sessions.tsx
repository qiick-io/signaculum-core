import type { ColumnDef } from '@tanstack/react-table';
import { Head, router, usePage } from '@inertiajs/react';
import { LogOut, Monitor } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { TruncatedText } from '@/components/admin/truncated-text';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import { formatRelativeTime } from '@/lib/relative-time';
import {
    destroy,
    destroyOthers,
    index as sessionsIndex,
} from '@/routes/sessions';
import type { BreadcrumbItem, BrowserSession } from '@/types';

/**
 * Settings → Sessions: every browser signed in to this account, with sign-out per
 * browser and for all other browsers. The table follows app-ui `list-page.md`
 * (TablePanel, row actions in the last column) inside the settings pane.
 */
export default function Sessions({ sessions }: { sessions: BrowserSession[] }) {
    const { t } = useTranslation();
    const { locale } = usePage().props;
    const [sessionToRevoke, setSessionToRevoke] =
        useState<BrowserSession | null>(null);
    const [isRevokingOthers, setIsRevokingOthers] = useState(false);
    const [isConfirming, setIsConfirming] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = settingsBreadcrumbs(
        t('settings.sessions.breadcrumb'),
        sessionsIndex(),
        t('settings.layout.title'),
        editProfile(),
    );

    const hasOtherSessions = sessions.some(
        (session) => !session.isCurrentDevice,
    );

    const confirmRevoke = () => {
        setIsConfirming(true);

        const visit = sessionToRevoke
            ? destroy(sessionToRevoke.publicId)
            : destroyOthers();

        router.visit(visit, {
            preserveScroll: true,
            onFinish: () => {
                setIsConfirming(false);
                setSessionToRevoke(null);
                setIsRevokingOthers(false);
            },
        });
    };

    const columns: ColumnDef<BrowserSession>[] = [
        {
            id: 'name',
            header: t('settings.sessions.columns.browser'),
            cell: ({ row: { original: session } }) => (
                <div className="flex items-center gap-2">
                    <Monitor
                        className="size-4 shrink-0 text-muted-foreground"
                        aria-hidden
                    />
                    <TruncatedText
                        className="font-medium"
                        text={t('settings.sessions.browserOnPlatform', {
                            browser: session.browser,
                            platform: session.platform,
                        })}
                    />
                    {session.isCurrentDevice && (
                        <Badge variant="success">
                            {t('settings.sessions.thisDevice')}
                        </Badge>
                    )}
                </div>
            ),
        },
        {
            id: 'ip-address',
            header: t('settings.sessions.columns.ipAddress'),
            meta: { cellClassName: 'font-mono text-xs text-muted-foreground' },
            cell: ({ row }) => row.original.ipAddress ?? '—',
        },
        {
            id: 'last-active',
            header: t('settings.sessions.columns.lastActive'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) =>
                formatRelativeTime(row.original.lastActiveAt, locale),
        },
        {
            id: 'actions',
            header: t('common.actions'),
            size: 40,
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row: { original: session } }) =>
                session.isCurrentDevice ? null : (
                    <DataTableRowActions label={t('common.actions')}>
                        <HeaderIconButton
                            size="icon-sm"
                            label={t('settings.sessions.signOut')}
                            onClick={() => setSessionToRevoke(session)}
                        >
                            <LogOut />
                        </HeaderIconButton>
                    </DataTableRowActions>
                ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.sessions.head')} />

            <h1 className="sr-only">{t('settings.sessions.head')}</h1>

            <SettingsLayout wide>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={t('settings.sessions.title')}
                        description={t('settings.sessions.description')}
                    />

                    {sessions.length === 0 ? (
                        <PageEmptyState
                            compact
                            icon={Monitor}
                            title={t('settings.sessions.emptyTitle')}
                            description={t(
                                'settings.sessions.emptyDescription',
                            )}
                        />
                    ) : (
                        <DataTable
                            data={sessions}
                            columns={columns}
                            getRowId={(record) => record.publicId}
                            columnPinning={{
                                left: ['name'],
                                right: ['actions'],
                            }}
                        />
                    )}

                    {hasOtherSessions ? (
                        <div className="flex justify-end">
                            <Button
                                variant="destructive-outline"
                                onClick={() => setIsRevokingOthers(true)}
                                data-test="sign-out-other-sessions"
                            >
                                <LogOut />
                                {t('settings.sessions.signOutOthers')}
                            </Button>
                        </div>
                    ) : null}
                </div>

                <ConfirmDestructiveDialog
                    open={sessionToRevoke !== null || isRevokingOthers}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setSessionToRevoke(null);
                            setIsRevokingOthers(false);
                        }
                    }}
                    title={
                        isRevokingOthers
                            ? t('settings.sessions.confirm.othersTitle')
                            : t('settings.sessions.confirm.title')
                    }
                    description={
                        isRevokingOthers
                            ? t('settings.sessions.confirm.othersDescription')
                            : t('settings.sessions.confirm.description')
                    }
                    confirmLabel={t('settings.sessions.signOut')}
                    confirming={isConfirming}
                    onConfirm={confirmRevoke}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
