import { createInertiaApp, router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AppErrorBoundary } from '@/components/app-error-boundary';
import { AppToaster } from '@/components/app-toaster';
import { FocusAfterNavigation } from '@/components/focus-after-navigation';
import { IdentityConfirmationPrompt } from '@/components/identity-confirmation-prompt';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { initializeTheme } from '@/hooks/use-appearance';
import AuthLayout from '@/layouts/auth-layout';
import { initI18n } from '@/lib/i18n';
import { identityConfirmationVisit } from '@/lib/identity-confirmation';
import { routeProgress } from '@/lib/route-progress';
import { applyThemeCss } from '@/lib/theme-css';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Signed-in pages wrap themselves in AppLayout, as in externa-core; the guest pages
// (login, consent screen) keep the starter kit's layout resolver.
void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) =>
        name.startsWith('auth/') || name.startsWith('oauth/')
            ? AuthLayout
            : null,
    strictMode: true,
    defaults: { visitOptions: identityConfirmationVisit },
    withApp(app: ReactNode, { page }) {
        initI18n(
            typeof page.props.locale === 'string' ? page.props.locale : 'en',
        );

        return (
            <AppErrorBoundary>
                <TooltipProvider delayDuration={0}>
                    <FocusAfterNavigation />
                    {app}
                    <AppToaster />
                    <IdentityConfirmationPrompt />
                </TooltipProvider>
            </AppErrorBoundary>
        );
    },
    progress: routeProgress,
});

initializeTheme();
initializeAccessibilityPreferences();

// The server renders the theme CSS once per full page load. Organisation brand colours
// apply only on sign-in and consent, so re-apply the shared theme on every Inertia visit:
// otherwise the organisation colour would stay on the dashboard after signing in.
router.on('navigate', (event) => {
    const themeCss = event.detail.page.props.projectAppearance?.themeCss;

    if (themeCss) {
        applyThemeCss(themeCss);
    }
});
