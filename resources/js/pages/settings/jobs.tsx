import { ListTodo } from 'lucide-react';
import { SettingsPlaceholderPage } from '@/components/settings/settings-placeholder-page';

/** System → Jobs: queue inspection is not offered in Settings yet. */
export default function JobsSettingsPage() {
    return (
        <SettingsPlaceholderPage
            titleKey="settings.jobs.title"
            descriptionKey="settings.jobs.description"
            emptyTitleKey="settings.jobs.emptyTitle"
            emptyDescriptionKey="settings.jobs.emptyDescription"
            icon={ListTodo}
            breadcrumbHref="/settings/jobs"
        />
    );
}
