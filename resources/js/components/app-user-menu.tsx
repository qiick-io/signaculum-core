import { Link, router, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { NavUser } from '@/components/nav-user';
import { UserMenuContent } from '@/components/user-menu-content';
import { destroy as stopImpersonation } from '@/routes/impersonation';
import { useAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { useAppearance } from '@/hooks/use-appearance';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import i18n from '@/lib/i18n';
import { clearCommandPaletteRecents } from '@/lib/command-palette-recents';
import { defaultReportBugHref } from '@/lib/product-info';
import { logout } from '@/routes';
import { update as updateLocale } from '@/routes/locale';
import { edit } from '@/routes/profile';
import type { User } from '@/types';

/**
 * Signaculum's user menu on the registry `nav-user` item (app-ui): profile settings, language
 * (saved on the server, then applied to i18next and `<html lang>`), appearance, accessibility,
 * Report a Bug and logout. The registry components are generic; this wires them to Signaculum's
 * routes, hooks and shared props.
 */
function AppUserMenuContent({ user }: { user: User }) {
    const cleanup = useMobileNavigation();
    const { locale, availableLocales, instanceSettings } = usePage().props;
    const { appearance, updateAppearance } = useAppearance();
    const {
        highContrastEnabled,
        reduceMotionEnabled,
        toggleHighContrast,
        toggleReduceMotion,
    } = useAccessibilityPreferences();

    const changeLocale = (next: string): void => {
        if (next === locale) {
            return;
        }

        router.patch(
            updateLocale.url(),
            { locale: next },
            {
                preserveScroll: true,
                onSuccess: () => {
                    void i18n.changeLanguage(next).then(() => {
                        document.documentElement.lang = next.replace('_', '-');
                    });
                },
            },
        );
    };

    return (
        <UserMenuContent
            user={user}
            settingsHref={edit()}
            logoutHref={logout()}
            reportBugHref={
                instanceSettings.reportBugUrl?.trim() || defaultReportBugHref
            }
            onNavigate={cleanup}
            onLogout={() => {
                // Drop Inertia cache and every palette recent key so the next
                // account on this browser never sees this user's pages or ⌘K history.
                clearCommandPaletteRecents();
                router.flushAll();
            }}
            locale={{
                current: locale,
                options: availableLocales,
                onChange: changeLocale,
            }}
            appearance={{ value: appearance, onChange: updateAppearance }}
            accessibility={{
                highContrast: highContrastEnabled,
                reduceMotion: reduceMotionEnabled,
                onToggleHighContrast: toggleHighContrast,
                onToggleReduceMotion: toggleReduceMotion,
            }}
        />
    );
}

/**
 * The sidebar user menu for the signed-in user, with the release version line under it.
 * Signaculum has no realtime connection, so the avatar shows no connection dot.
 */
export function AppNavUser() {
    const { t } = useTranslation();
    const { auth, appVersion, appBuild } = usePage().props;

    if (!auth.user) {
        return null;
    }

    return (
        <NavUser
            user={auth.user}
            version={appVersion || 'dev'}
            build={appBuild ?? undefined}
        >
            {auth.impersonation ? (
                <DropdownMenuItem asChild>
                    <Link href={stopImpersonation()} as="button">
                        {t('impersonation.stop')}
                    </Link>
                </DropdownMenuItem>
            ) : (
                <AppUserMenuContent user={auth.user} />
            )}
        </NavUser>
    );
}
