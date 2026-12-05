import { Link, usePage } from '@inertiajs/react';
import {
    AppWindow,
    Bug,
    Gauge,
    Globe,
    History,
    Info,
    KeyRound,
    ListTodo,
    LockKeyhole,
    Mail,
    Palette,
    PanelLeft,
    Plug,
    Server,
    Shield,
    ShieldCheck,
    User,
    Users,
    type LucideIcon,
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

/** Fleet settings icons kept in the product until the registry pin exports them. */
const settingsIcons = {
    profile: User,
    security: Shield,
    sessions: History,
    'connected-apps': AppWindow,
    'api-keys': KeyRound,
    general: Info,
    localization: Globe,
    'authentication-security': LockKeyhole,
    mail: Mail,
    appearance: Palette,
    sidebar: PanelLeft,
    performance: Gauge,
    integrations: Plug,
    roles: Users,
    permissions: ShieldCheck,
    jobs: ListTodo,
    system: Server,
    'report-a-bug': Bug,
} as const satisfies Record<string, LucideIcon>;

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

    const settingsLink = (href: string, icon: LucideIcon) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    const links = {
        profile: settingsLink(edit.url(), settingsIcons.profile),
        security: settingsLink(editSecurity.url(), settingsIcons.security),
        sessions: settingsLink(sessions.url(), settingsIcons.sessions),
        'connected-apps': settingsLink(
            connectedApplications.url(),
            settingsIcons['connected-apps'],
        ),
        ...(can(PermissionEnum.CanShowApiKeys)
            ? {
                  'api-keys': settingsLink(
                      settingsApiKeys.url(),
                      settingsIcons['api-keys'],
                  ),
              }
            : {}),
        ...(can(PermissionEnum.CanManageSettings)
            ? {
                  general: settingsLink(
                      editInstance.url(),
                      settingsIcons.general,
                  ),
                  localization: settingsLink(
                      editLocalization.url(),
                      settingsIcons.localization,
                  ),
                  'authentication-security': settingsLink(
                      editInstanceSecurity.url(),
                      settingsIcons['authentication-security'],
                  ),
                  mail: settingsLink('/settings/mail', settingsIcons.mail),
                  appearance: settingsLink(
                      editAppearance.url(),
                      settingsIcons.appearance,
                  ),
                  sidebar: settingsLink(
                      '/settings/sidebar',
                      settingsIcons.sidebar,
                  ),
                  performance: settingsLink(
                      '/settings/performance',
                      settingsIcons.performance,
                  ),
                  integrations: settingsLink(
                      integrationsIndex.url(),
                      settingsIcons.integrations,
                  ),
                  roles: settingsLink('/settings/roles', settingsIcons.roles),
                  permissions: settingsLink(
                      '/settings/permissions',
                      settingsIcons.permissions,
                  ),
                  jobs: settingsLink('/settings/jobs', settingsIcons.jobs),
                  system: settingsLink(
                      '/settings/system',
                      settingsIcons.system,
                  ),
              }
            : {}),
        'report-a-bug': {
            href:
                instanceSettings.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL,
            icon: settingsIcons['report-a-bug'],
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
