import {
    AppCommandPaletteProvider,
    AppCommandPaletteTrigger,
} from '@/components/app-command-palette';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { ImpersonationBanner } from '@/components/impersonation-banner';
import { ShortcutsProvider } from '@/components/keyboard-shortcuts';
import { SkipToContent } from '@/components/skip-to-content';
import type { AppLayoutProps } from '@/types';

/**
 * Authenticated app layout with collapsible sidebar, header bar, command palette
 * and keyboard shortcuts help (`?`).
 */
export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
    headerActions,
}: AppLayoutProps) {
    return (
        <ShortcutsProvider>
            <AppCommandPaletteProvider>
                <AppShell variant="sidebar">
                    <SkipToContent />
                    <AppSidebar />
                    <AppContent
                        variant="sidebar"
                        id="main-content"
                        className="overflow-hidden"
                        tabIndex={-1}
                    >
                        <ImpersonationBanner />
                        <AppSidebarHeader
                            breadcrumbs={breadcrumbs}
                            leading={<AppCommandPaletteTrigger />}
                            actions={headerActions}
                        />
                        <div className="flex min-h-0 flex-1 flex-col overflow-hidden">
                            {children}
                        </div>
                    </AppContent>
                </AppShell>
            </AppCommandPaletteProvider>
        </ShortcutsProvider>
    );
}
