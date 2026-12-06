import { Link } from '@inertiajs/react';
import { Mail, Settings, Users } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { index as organisationsInvitations } from '@/routes/organisations/invitations';
import {
    show as organisationsShow,
    settings as organisationsSettings,
} from '@/routes/organisations';

export type OrganisationView = 'members' | 'invitations' | 'settings';

/**
 * Organisation view tabs (Members / Invitations / Settings), each with its own URL
 * per app-ui `page.md` (line tabs under the header, Link triggers, no TabsContent).
 */
export function OrganisationViewTabs({
    organisationId,
    view,
}: {
    organisationId: string;
    view: OrganisationView;
}) {
    const { t } = useTranslation();

    const views: {
        id: OrganisationView;
        href: string;
        icon: typeof Users;
        label: string;
    }[] = [
        {
            id: 'members',
            href: organisationsShow.url(organisationId),
            icon: Users,
            label: t('organisations.views.members'),
        },
        {
            id: 'invitations',
            href: organisationsInvitations.url(organisationId),
            icon: Mail,
            label: t('organisations.views.invitations'),
        },
        {
            id: 'settings',
            href: organisationsSettings.url(organisationId),
            icon: Settings,
            label: t('organisations.views.settings'),
        },
    ];

    return (
        <Tabs
            value={view}
            activationMode="manual"
            className="overflow-x-auto border-b px-4"
        >
            <TabsList
                variant="line"
                aria-label={t('organisations.views.label')}
            >
                {views.map((entry) => {
                    const Icon = entry.icon;

                    return (
                        <TabsTrigger
                            key={entry.id}
                            value={entry.id}
                            asChild
                            aria-controls={undefined}
                        >
                            <Link href={entry.href} prefetch>
                                <Icon className="size-4" aria-hidden />
                                {entry.label}
                            </Link>
                        </TabsTrigger>
                    );
                })}
            </TabsList>
        </Tabs>
    );
}
