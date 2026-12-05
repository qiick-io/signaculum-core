import { Users } from 'lucide-react';
import { SettingsPlaceholderPage } from '@/components/settings/settings-placeholder-page';

/** Access → Roles: role screens stay on users and groups for now. */
export default function RolesSettingsPage() {
    return (
        <SettingsPlaceholderPage
            titleKey="settings.roles.title"
            descriptionKey="settings.roles.description"
            emptyTitleKey="settings.roles.emptyTitle"
            emptyDescriptionKey="settings.roles.emptyDescription"
            icon={Users}
            breadcrumbHref="/settings/roles"
        />
    );
}
