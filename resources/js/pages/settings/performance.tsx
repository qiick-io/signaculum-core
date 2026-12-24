import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import PerformanceSettingsController from '@/actions/App/Http/Controllers/Settings/PerformanceSettingsController';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import AppLayout from '@/layouts/app-layout';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import type { BreadcrumbItem } from '@/types';

type FlushAction = {
    key: string;
    title: string;
    description: string;
    button: string;
    url: string;
};

type Status = {
    cacheStore: string;
    queueConnection: string;
    appEnv: string;
    appDebug: boolean;
};

type Bootstrap = {
    configCached: boolean;
    routesCached: boolean;
    eventsCached: boolean;
    packagesCached: boolean;
};

/**
 * Instance → Performance: runtime and bootstrap cache status with permission-cache flush.
 */
export default function PerformanceSettingsPage({
    status,
    bootstrap,
}: {
    status: Status;
    bootstrap: Bootstrap;
}) {
    const { t } = useTranslation();
    const [flushing, setFlushing] = useState<string | null>(null);

    const breadcrumbs: BreadcrumbItem[] = settingsBreadcrumbs(
        t('settingsNavigation.items.performance'),
        '/settings/performance',
        t('settings.layout.title'),
        editProfile(),
    );

    const flushActions: FlushAction[] = [
        {
            key: 'spatiePermissions',
            title: t('settings.performance.flushSpatiePermissionsTitle'),
            description: t(
                'settings.performance.flushSpatiePermissionsDescription',
            ),
            button: t('settings.performance.flushSpatiePermissionsButton'),
            url: PerformanceSettingsController.flushSpatiePermissions.url(),
        },
    ];

    const runFlush = (action: FlushAction): void => {
        setFlushing(action.key);
        router.post(
            action.url,
            {},
            {
                preserveScroll: true,
                onFinish: () => setFlushing(null),
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settingsNavigation.items.performance')} />

            <h1 className="sr-only">
                {t('settingsNavigation.items.performance')}
            </h1>

            <SettingsLayout>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.performance')}
                    description={t('settings.performance.description')}
                />
                <div className="space-y-12">
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.performance.statusTitle')}
                            description={t(
                                'settings.performance.statusDescription',
                            )}
                        />

                        <dl className="grid gap-4 text-sm">
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.cacheStore')}
                                </dt>
                                <dd
                                    className="font-mono"
                                    data-test="performance-cache-store"
                                >
                                    {status.cacheStore}
                                </dd>
                            </div>
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.queueConnection')}
                                </dt>
                                <dd
                                    className="font-mono"
                                    data-test="performance-queue-connection"
                                >
                                    {status.queueConnection}
                                </dd>
                            </div>
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.appEnv')}
                                </dt>
                                <dd
                                    className="font-mono"
                                    data-test="performance-app-env"
                                >
                                    {status.appEnv}
                                </dd>
                            </div>
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.appDebug')}
                                </dt>
                                <dd data-test="performance-app-debug">
                                    {status.appDebug
                                        ? t('settings.performance.yes')
                                        : t('settings.performance.no')}
                                </dd>
                            </div>
                        </dl>
                    </div>

                    <Separator />

                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.performance.bootstrapTitle')}
                            description={t(
                                'settings.performance.bootstrapDescription',
                            )}
                        />

                        <dl className="grid gap-4 text-sm">
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.configCached')}
                                </dt>
                                <dd data-test="performance-config-cached">
                                    {bootstrap.configCached
                                        ? t('settings.performance.yes')
                                        : t('settings.performance.no')}
                                </dd>
                            </div>
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.routesCached')}
                                </dt>
                                <dd data-test="performance-routes-cached">
                                    {bootstrap.routesCached
                                        ? t('settings.performance.yes')
                                        : t('settings.performance.no')}
                                </dd>
                            </div>
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.eventsCached')}
                                </dt>
                                <dd data-test="performance-events-cached">
                                    {bootstrap.eventsCached
                                        ? t('settings.performance.yes')
                                        : t('settings.performance.no')}
                                </dd>
                            </div>
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">
                                    {t('settings.performance.packagesCached')}
                                </dt>
                                <dd data-test="performance-packages-cached">
                                    {bootstrap.packagesCached
                                        ? t('settings.performance.yes')
                                        : t('settings.performance.no')}
                                </dd>
                            </div>
                        </dl>
                    </div>

                    <Separator />

                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.performance.flushTitle')}
                            description={t(
                                'settings.performance.flushDescription',
                            )}
                        />

                        <div className="space-y-6">
                            {flushActions.map((action) => (
                                <div key={action.key} className="space-y-3">
                                    <div className="space-y-1">
                                        <p className="text-sm font-medium">
                                            {action.title}
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            {action.description}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={flushing !== null}
                                        data-test={`performance-flush-${action.key}`}
                                        onClick={() => runFlush(action)}
                                    >
                                        {flushing === action.key
                                            ? t('settings.performance.flushing')
                                            : action.button}
                                    </Button>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
