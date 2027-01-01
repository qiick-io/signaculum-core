import { Head, Link, usePage } from '@inertiajs/react';
import { AppWindow } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { KpiTile } from '@/components/charts/kpi-tile';
import { InstanceHealthCard } from '@/components/instance-health-card';
import type { InstanceHealthSnapshot } from '@/components/instance-health-card';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLayout } from '@/components/layout/page-layout';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { formatNumber } from '@/lib/format';
import { formatRelativeTime } from '@/lib/relative-time';
import { dashboard } from '@/routes';
import { index as connectedApplicationsIndex } from '@/routes/connected-applications';
import { edit as editSecurity } from '@/routes/security';
import { index as sessionsIndex } from '@/routes/sessions';
import type { BreadcrumbItem, ConnectedApplication } from '@/types';

type HomeProps = {
    activeSessionCount: number;
    isActiveSessionCountCapped: boolean;
    connectedApplications: ConnectedApplication[];
    connectedApplicationCount: number;
    isConnectedApplicationCountCapped: boolean;
    hasTwoFactor: boolean;
    passkeyCount: number;
    instanceHealth?: InstanceHealthSnapshot | null;
};

/**
 * Home: where a direct login lands. Key numbers of the account as linked KpiTiles and the
 * connected applications in a flat card (app-ui `dashboard.md`). The tiles have no delta or
 * sparkline: they are current account state with no previous period or daily history.
 */
export default function Dashboard({
    activeSessionCount,
    isActiveSessionCountCapped,
    connectedApplications,
    connectedApplicationCount,
    isConnectedApplicationCountCapped,
    hasTwoFactor,
    passkeyCount,
    instanceHealth,
}: HomeProps) {
    const { t } = useTranslation();
    const { locale } = usePage().props;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('home.breadcrumb'), href: dashboard() },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('home.head')} />

            <h1 className="sr-only">{t('home.head')}</h1>

            <PageLayout scrollContent>
                <div className="flex flex-col gap-4">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <KpiTile
                            label={t('home.stats.sessions')}
                            value={
                                isActiveSessionCountCapped
                                    ? `${formatNumber(activeSessionCount)}+`
                                    : formatNumber(activeSessionCount)
                            }
                            href={sessionsIndex.url()}
                        />
                        <KpiTile
                            label={t('home.stats.applications')}
                            value={
                                isConnectedApplicationCountCapped
                                    ? `${formatNumber(connectedApplicationCount)}+`
                                    : formatNumber(connectedApplicationCount)
                            }
                            href={connectedApplicationsIndex.url()}
                        />
                        <KpiTile
                            label={t('home.stats.twoFactor')}
                            value={
                                hasTwoFactor
                                    ? t('home.stats.twoFactorOn')
                                    : t('home.stats.twoFactorOff')
                            }
                            href={`${editSecurity.url()}#two-factor`}
                        />
                        <KpiTile
                            label={t('home.stats.passkeys')}
                            value={passkeyCount}
                            href={`${editSecurity.url()}#passkeys`}
                        />
                    </div>

                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle>
                                {t('home.applications.title')}
                            </CardTitle>
                            <CardDescription>
                                {t('home.applications.description')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {connectedApplications.length === 0 ? (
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
                                <ul className="max-h-64 divide-y overflow-auto">
                                    {connectedApplications.map(
                                        (application) => (
                                            <li
                                                key={application.clientId}
                                                className="flex items-center justify-between gap-4 py-2"
                                            >
                                                <span className="truncate font-medium">
                                                    {application.name}
                                                </span>
                                                <span className="shrink-0 text-sm text-muted-foreground">
                                                    {formatRelativeTime(
                                                        application.lastAuthorizedAt,
                                                        locale,
                                                    )}
                                                </span>
                                            </li>
                                        ),
                                    )}
                                </ul>
                            )}
                            {connectedApplications.length <
                                connectedApplicationCount && (
                                <p className="mt-3 text-sm text-muted-foreground">
                                    {t(
                                        isConnectedApplicationCountCapped
                                            ? 'common.showingCappedCount'
                                            : 'common.showingCount',
                                        {
                                            shown: formatNumber(
                                                connectedApplications.length,
                                            ),
                                            total: formatNumber(
                                                connectedApplicationCount,
                                            ),
                                        },
                                    )}
                                </p>
                            )}
                            {connectedApplications.length > 0 ? (
                                <Link
                                    href={connectedApplicationsIndex()}
                                    className="mt-3 inline-block text-sm underline-offset-4 hover:underline"
                                >
                                    {t('home.applications.manage')}
                                </Link>
                            ) : null}
                        </CardContent>
                    </Card>
                    {instanceHealth !== undefined ? (
                        <InstanceHealthCard health={instanceHealth} />
                    ) : null}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
