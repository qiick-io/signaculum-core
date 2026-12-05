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
import type { MainNavItem } from '@/components/nav-main';
import { useAppNavItems } from '@/hooks/use-app-nav-items';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import {
    clearCommandPaletteRecents,
    commandPaletteRecentStorageKey,
} from '@/lib/command-palette-recents';
import { navigationCommandPaletteItems } from '@/lib/command-palette-search';
import type { NavItem } from '@/types';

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

function navHrefToString(href: NavItem['href']): string {
    if (typeof href === 'string') {
        return href;
    }

    if (
        href !== null &&
        typeof href === 'object' &&
        'url' in href &&
        typeof href.url === 'string'
    ) {
        return href.url;
    }

    return String(href);
}

function toPaletteEntries(items: MainNavItem[]) {
    return items.map((item) => ({
        title: item.title,
        href: navHrefToString(item.href),
        icon: item.icon ?? undefined,
    }));
}

/**
 * Holds palette open state for the authenticated shell so the header trigger
 * and the dialog share one controller. Page groups come from the same menus
 * as the sidebar (`useAppNavItems`).
 */
export function AppCommandPaletteProvider({
    children,
}: {
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const cleanup = useMobileNavigation();
    const { platformNavItems, adminNavItems } = useAppNavItems();
    const [isOpen, setIsOpen] = useState(false);
    const userPublicId =
        typeof auth.user?.subject === 'string'
            ? auth.user.subject
            : String(auth.user?.id ?? 'anonymous');
    const recentStorageKey = commandPaletteRecentStorageKey(userPublicId);

    const groups = useMemo<CommandPaletteGroup[]>(() => {
        // Drop other users' recents when this account opens the palette.
        clearCommandPaletteRecents(recentStorageKey);

        return [
            {
                id: 'navigation',
                heading: t('shortcuts.groupNavigation'),
                items: navigationCommandPaletteItems([
                    {
                        title: t('nav.platform'),
                        items: toPaletteEntries(platformNavItems),
                    },
                    ...(adminNavItems.length > 0
                        ? [
                              {
                                  title: t('nav.admin'),
                                  items: toPaletteEntries(adminNavItems),
                              },
                          ]
                        : []),
                ]),
            },
        ];
    }, [adminNavItems, platformNavItems, recentStorageKey, t]);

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
                recentStorageKey={recentStorageKey}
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
