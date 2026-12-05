import { ShieldCheck } from 'lucide-react';
import { SettingsPlaceholderPage } from '@/components/settings/settings-placeholder-page';

/** Access → Permissions: permission sync remains the Artisan command for now. */
export default function PermissionsSettingsPage() {
    return (
        <SettingsPlaceholderPage
            titleKey="settings.permissions.title"
            descriptionKey="settings.permissions.description"
            emptyTitleKey="settings.permissions.emptyTitle"
            emptyDescriptionKey="settings.permissions.emptyDescription"
            icon={ShieldCheck}
            breadcrumbHref="/settings/permissions"
        />
    );
}
