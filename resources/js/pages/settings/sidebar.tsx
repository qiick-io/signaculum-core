import { Head } from '@inertiajs/react';
import { PanelLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import type { BreadcrumbItem } from '@/types';

/**
 * Instance → Sidebar: fixed IdP navigation (documented product exception).
 * Peers that expose sidebar_modules keep a reorder form; Signaculum does not.
 */
export default function SidebarSettingsPage() {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.sidebar');
    const breadcrumbs: BreadcrumbItem[] = settingsBreadcrumbs(
        title,
        '/settings/sidebar',
        t('settings.layout.title'),
        editProfile(),
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            <h1 className="sr-only">{title}</h1>
            <SettingsLayout>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.sidebar.description')}
                    />
                    <div data-test="sidebar-fixed-nav">
                        <PageEmptyState
                            icon={PanelLeft}
                            title={t('settings.sidebar.emptyTitle')}
                            description={t('settings.sidebar.emptyDescription')}
                        />
                    </div>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
