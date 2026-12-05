import { Server } from 'lucide-react';
import { SettingsPlaceholderPage } from '@/components/settings/settings-placeholder-page';

/** System → System: health stays on /health; no install console here yet. */
export default function SystemSettingsPage() {
    return (
        <SettingsPlaceholderPage
            titleKey="settings.system.title"
            descriptionKey="settings.system.description"
            emptyTitleKey="settings.system.emptyTitle"
            emptyDescriptionKey="settings.system.emptyDescription"
            icon={Server}
            breadcrumbHref="/settings/system"
        />
    );
}
