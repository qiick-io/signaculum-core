import { Gauge } from 'lucide-react';
import { SettingsPlaceholderPage } from '@/components/settings/settings-placeholder-page';

/** Instance → Performance: cache and runtime tuning are not offered yet. */
export default function PerformanceSettingsPage() {
    return (
        <SettingsPlaceholderPage
            titleKey="settings.performance.title"
            descriptionKey="settings.performance.description"
            emptyTitleKey="settings.performance.emptyTitle"
            emptyDescriptionKey="settings.performance.emptyDescription"
            icon={Gauge}
            breadcrumbHref="/settings/performance"
        />
    );
}
