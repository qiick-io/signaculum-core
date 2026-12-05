import { Link, usePage } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    SettingsNavigation,
    settingsNavigationIcons,
} from '@/components/settings-navigation';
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
import { index as integrationsIndex } from '@/routes/instance/webhooks';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { index as sessions } from '@/routes/sessions';
import { index as settingsApiKeys } from '@/routes/settings/api-keys';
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

    const settingsLink = (
        href: string,
        icon: (typeof settingsNavigationIcons)[keyof typeof settingsNavigationIcons],
    ) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    const links = {
        profile: settingsLink(edit.url(), settingsNavigationIcons.profile),
        security: settingsLink(
            editSecurity.url(),
            settingsNavigationIcons.security,
        ),
        sessions: settingsLink(
            sessions.url(),
            settingsNavigationIcons.sessions,
        ),
        'connected-apps': settingsLink(
            connectedApplications.url(),
            settingsNavigationIcons['connected-apps'],
        ),
        ...(can(PermissionEnum.CanShowApiKeys)
            ? {
                  'api-keys': settingsLink(
                      settingsApiKeys.url(),
                      settingsNavigationIcons['api-keys'],
                  ),
              }
            : {}),
        ...(can(PermissionEnum.CanManageSettings)
            ? {
                  general: settingsLink(
                      editInstance.url(),
                      settingsNavigationIcons.general,
                  ),
                  localization: settingsLink(
                      editLocalization.url(),
                      settingsNavigationIcons.localization,
                  ),
                  'authentication-security': settingsLink(
                      editInstanceSecurity.url(),
                      settingsNavigationIcons['authentication-security'],
                  ),
                  appearance: settingsLink(
                      editAppearance.url(),
                      settingsNavigationIcons.appearance,
                  ),
                  integrations: settingsLink(
                      integrationsIndex.url(),
                      settingsNavigationIcons.integrations,
                  ),
                  'email-templates': settingsLink(
                      editEmailTemplates.url(),
                      Mail,
                  ),
              }
            : {}),
        'report-a-bug': {
            href:
                instanceSettings.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL,
            icon: settingsNavigationIcons['report-a-bug'],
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
