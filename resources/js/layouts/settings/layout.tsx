import { Link, usePage } from '@inertiajs/react';
import {
    AppWindow,
    Bug,
    Globe,
    History,
    Info,
    KeyRound,
    LockKeyhole,
    Mail,
    Palette,
    Shield,
    User,
    Webhook,
} from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { SettingsNavigation } from '@/components/settings-navigation';
import { Separator } from '@/components/ui/separator';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { index as connectedApplications } from '@/routes/connected-applications';
import { edit as editInstance } from '@/routes/instance';
import { edit as editEmailTemplates } from '@/routes/instance/email-templates';
import { edit as editLocalization } from '@/routes/instance/localization';
import { edit as editInstanceSecurity } from '@/routes/instance/security';
import { index as webhooksIndex } from '@/routes/instance/webhooks';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { index as sessions } from '@/routes/sessions';
import { index as organisationApiKeys } from '@/routes/settings/organisation-api-keys';
import navigation from './settings-navigation.json';

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/signaculum-core/issues/new?template=bug_report.yml';

type SettingsLayoutProps = PropsWithChildren<{
    /** Wider content pane for tables (sessions, connected apps). */
    wide?: boolean;
}>;

/** Renders the fleet settings menu with only the links the current user can visit. */
export default function SettingsLayout({
    children,
    wide = false,
}: SettingsLayoutProps) {
    const { t } = useTranslation();
    const { isCurrentUrl } = useCurrentUrl();
    const { can } = useCan();
    const { instanceSettings } = usePage().props;

    const settingsLink = (href: string, icon: typeof User) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    const links = {
        profile: settingsLink(edit.url(), User),
        security: settingsLink(editSecurity.url(), Shield),
        sessions: settingsLink(sessions.url(), History),
        'connected-apps': settingsLink(connectedApplications.url(), AppWindow),
        ...(can(PermissionEnum.CanManageSettings)
            ? {
                  general: settingsLink(editInstance.url(), Info),
                  localization: settingsLink(editLocalization.url(), Globe),
                  'authentication-security': settingsLink(
                      editInstanceSecurity.url(),
                      LockKeyhole,
                  ),
                  appearance: settingsLink(editAppearance.url(), Palette),
                  'email-templates': settingsLink(
                      editEmailTemplates.url(),
                      Mail,
                  ),
                  webhooks: settingsLink(webhooksIndex.url(), Webhook),
              }
            : {}),
        ...(can(PermissionEnum.CanShowApiKeys)
            ? {
                  'organisation-api-keys': settingsLink(
                      organisationApiKeys.url(),
                      KeyRound,
                  ),
              }
            : {}),
        'report-a-bug': {
            href:
                instanceSettings.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL,
            icon: Bug,
        },
    };

    return (
        <div className="flex min-h-0 flex-1 flex-col overflow-y-auto px-4 py-6 lg:overflow-hidden">
            <Heading
                title={t('settings.layout.title')}
                description={t('settings.layout.description')}
            />

            <div className="flex flex-col lg:min-h-0 lg:flex-1 lg:flex-row lg:space-x-12">
                <aside className="w-full max-w-xl shrink-0 lg:w-48">
                    <SettingsNavigation
                        navigation={navigation}
                        links={links}
                        linkComponent={Link}
                    />
                </aside>

                <Separator className="my-6 shrink-0 lg:hidden" />

                <div
                    className={cn(
                        'min-w-0 lg:min-h-0 lg:flex-1 lg:overflow-y-auto',
                        wide ? 'md:max-w-4xl' : 'md:max-w-2xl',
                    )}
                >
                    <section
                        className={cn(
                            'space-y-12 pb-6',
                            wide ? 'max-w-4xl' : 'max-w-xl',
                        )}
                    >
                        {children}
                    </section>
                </div>
            </div>
        </div>
    );
}
