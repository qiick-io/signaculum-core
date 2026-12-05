import { router, usePage } from '@inertiajs/react';
import {
    createContext,
    useContext,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { useTranslation } from 'react-i18next';
import {
    CommandPalette,
    CommandPaletteTrigger,
    type CommandPaletteGroup,
} from '@/components/command-palette';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { navigationCommandPaletteItems } from '@/lib/command-palette-search';
import { dashboard } from '@/routes';
import { index as adminActivityLogsIndex } from '@/routes/admin/activity-logs';
import { index as adminAgentsIndex } from '@/routes/admin/agents';
import { index as adminApplicationsIndex } from '@/routes/admin/applications';
import { index as adminGroupsIndex } from '@/routes/admin/groups';
import { index as adminUsersIndex } from '@/routes/admin/users';
import { index as organizationsIndex } from '@/routes/organizations';
import { edit as editProfile } from '@/routes/profile';

type SearchResponse = {
    groups: Array<{
        type: string;
        items: Array<{
            id: string;
            label: string;
            description?: string;
            url: string;
        }>;
    }>;
};

type CommandPaletteUiContextValue = {
    open: () => void;
};

const CommandPaletteUiContext =
    createContext<CommandPaletteUiContextValue | null>(null);

/**
 * Holds palette open state for the authenticated shell so the header trigger
 * and the dialog share one controller.
 */
export function AppCommandPaletteProvider({
    children,
}: {
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const { can } = useCan();
    const cleanup = useMobileNavigation();
    const [isOpen, setIsOpen] = useState(false);
    const userPublicId =
        typeof auth.user?.subject === 'string'
            ? auth.user.subject
            : String(auth.user?.id ?? 'anonymous');

    const groups = useMemo<CommandPaletteGroup[]>(() => {
        const platform = [
            {
                title: t('nav.dashboard'),
                href: dashboard.url(),
            },
            {
                title: t('nav.organizations'),
                href: organizationsIndex.url(),
            },
            {
                title: t('nav.settings'),
                href: editProfile.url(),
            },
        ];

        const admin = [
            ...(can(PermissionEnum.CanShowUsers)
                ? [
                      {
                          title: t('nav.users'),
                          href: adminUsersIndex.url(),
                      },
                  ]
                : []),
            ...(can(PermissionEnum.CanShowGroups)
                ? [
                      {
                          title: t('nav.groups'),
                          href: adminGroupsIndex.url(),
                      },
                  ]
                : []),
            ...(can(PermissionEnum.CanShowApplications)
                ? [
                      {
                          title: t('nav.applications'),
                          href: adminApplicationsIndex.url(),
                      },
                  ]
                : []),
            ...(can(PermissionEnum.CanShowActivityLogs)
                ? [
                      {
                          title: t('nav.activityLog'),
                          href: adminActivityLogsIndex.url(),
                      },
                  ]
                : []),
            ...(can(PermissionEnum.CanShowAgents)
                ? [
                      {
                          title: t('nav.agents'),
                          href: adminAgentsIndex.url(),
                      },
                  ]
                : []),
        ];

        return [
            {
                id: 'navigation',
                heading: t('shortcuts.groupNavigation'),
                items: navigationCommandPaletteItems([
                    {
                        title: t('nav.platform'),
                        items: platform,
                    },
                    ...(admin.length > 0
                        ? [
                              {
                                  title: t('nav.admin'),
                                  items: admin,
                              },
                          ]
                        : []),
                ]),
            },
        ];
    }, [can, t]);

    const search = async (
        query: string,
        signal: AbortSignal,
    ): Promise<CommandPaletteGroup[]> => {
        const response = await fetch(
            `/search?query=${encodeURIComponent(query)}`,
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal,
            },
        );

        if (!response.ok) {
            throw new Error(`search failed: ${response.status}`);
        }

        const payload = (await response.json()) as SearchResponse;

        return payload.groups.map((group) => ({
            id: group.type,
            heading: t(`commandPalette.group.${group.type}`, {
                defaultValue: group.type,
            }),
            items: group.items.map((item) => ({
                id: item.id,
                label: item.label,
                description: item.description,
                href: item.url,
            })),
        }));
    };

    const contextValue = useMemo(
        () => ({
            open: () => setIsOpen(true),
        }),
        [],
    );

    return (
        <CommandPaletteUiContext.Provider value={contextValue}>
            {children}
            <CommandPalette
                open={isOpen}
                onOpenChange={setIsOpen}
                groups={groups}
                search={search}
                recentStorageKey={`signaculum.palette.recent.${userPublicId}`}
                onNavigate={(href) => {
                    cleanup();
                    router.visit(href);
                }}
            />
        </CommandPaletteUiContext.Provider>
    );
}

/** Header search icon that opens the palette (⌘K / Ctrl+K). */
export function AppCommandPaletteTrigger() {
    const context = useContext(CommandPaletteUiContext);

    if (!context) {
        throw new Error(
            'AppCommandPaletteTrigger must render inside AppCommandPaletteProvider.',
        );
    }

    return <CommandPaletteTrigger onOpen={context.open} />;
}
