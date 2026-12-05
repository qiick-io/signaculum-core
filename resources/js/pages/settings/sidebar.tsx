import { PanelLeft } from 'lucide-react';
import { SettingsPlaceholderPage } from '@/components/settings/settings-placeholder-page';

/** Instance → Sidebar: module order is not configurable yet. */
export default function SidebarSettingsPage() {
    return (
        <SettingsPlaceholderPage
            titleKey="settings.sidebar.title"
            descriptionKey="settings.sidebar.description"
            emptyTitleKey="settings.sidebar.emptyTitle"
            emptyDescriptionKey="settings.sidebar.emptyDescription"
            icon={PanelLeft}
            breadcrumbHref="/settings/sidebar"
        />
    );
}
