import { Link, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import AppLogo from '@/components/app-logo';
import { AppNavUser } from '@/components/app-user-menu';
import { NavMain } from '@/components/nav-main';
import { NotificationsBell } from '@/components/notifications/notifications-bell';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useAppNavItems } from '@/hooks/use-app-nav-items';
import { notificationsSource } from '@/lib/notifications';
import { dashboard } from '@/routes';

/**
 * Primary application sidebar (app-ui `shell.md`): logo, the Platform group, an
 * Admin group gated by effective permissions, then notifications and the user menu.
 */
export function AppSidebar() {
    const { t } = useTranslation();
    const { notifications, auth } = usePage().props;
    const { platformNavItems, adminNavItems } = useAppNavItems();
    const unreadCount =
        typeof notifications?.unread_count === 'number'
            ? notifications.unread_count
            : 0;

    return (
        <Sidebar collapsible="icon" variant="inset">
            {/*
              Real <nav> (not role=navigation on a div) so desktop chrome and the
              mobile Sheet both expose a labelled navigation landmark.
            */}
            <nav
                aria-label={t('a11y.mainNav')}
                className="flex h-full w-full flex-col"
            >
                <SidebarHeader className="pr-14 md:pr-2">
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton size="lg" asChild>
                                <Link href={dashboard()} prefetch>
                                    <AppLogo />
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarHeader>

                <SidebarContent>
                    <NavMain items={platformNavItems} />
                    <NavMain items={adminNavItems} label={t('nav.admin')} />
                </SidebarContent>

                <SidebarFooter>
                    <NotificationsBell
                        source={notificationsSource}
                        unreadCount={unreadCount}
                        timeZone={auth.user?.timezone}
                    />
                    <AppNavUser />
                </SidebarFooter>
            </nav>
        </Sidebar>
    );
}
