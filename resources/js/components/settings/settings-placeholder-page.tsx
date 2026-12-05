import { Head } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import type { BreadcrumbItem } from '@/types';

type SettingsPlaceholderPageProps = {
    titleKey: string;
    descriptionKey: string;
    emptyTitleKey: string;
    emptyDescriptionKey: string;
    icon: LucideIcon;
    breadcrumbHref: string;
};

/**
 * Standard settings shell for fleet pages whose feature is not wired yet.
 */
export function SettingsPlaceholderPage({
    titleKey,
    descriptionKey,
    emptyTitleKey,
    emptyDescriptionKey,
    icon: Icon,
    breadcrumbHref,
}: SettingsPlaceholderPageProps) {
    const { t } = useTranslation();
    const title = t(titleKey);
    const breadcrumbs: BreadcrumbItem[] = [
        {
            title,
            href: breadcrumbHref,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <SettingsLayout>
                <div className="space-y-6">
                    <Heading title={title} description={t(descriptionKey)} />
                    <PageEmptyState
                        icon={Icon}
                        title={t(emptyTitleKey)}
                        description={t(emptyDescriptionKey)}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
