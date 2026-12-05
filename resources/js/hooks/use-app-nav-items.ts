import {
    AppWindow,
    Bot,
    Building2,
    House,
    ScrollText,
    Settings,
    Users,
    UsersRound,
} from "lucide-react";
import { useMemo } from "react";
import { useTranslation } from "react-i18next";
import type { MainNavItem } from "@/components/nav-main";
import { PermissionEnum } from "@/enums/permission-enum";
import { useCan } from "@/hooks/use-can";
import { dashboard } from "@/routes";
import { index as adminActivityLogsIndex } from "@/routes/admin/activity-logs";
import { index as adminAgentsIndex } from "@/routes/admin/agents";
import { index as adminApplicationsIndex } from "@/routes/admin/applications";
import { index as adminGroupsIndex } from "@/routes/admin/groups";
import { index as adminUsersIndex } from "@/routes/admin/users";
import { index as organizationsIndex } from "@/routes/organizations";
import { edit as editProfile } from "@/routes/profile";

/**
 * The same Platform and Admin menu entries the sidebar renders (app-ui command-palette
 * provider contract). Palette and sidebar both call this hook so a permission-gated page
 * cannot drift between surfaces.
 */
export function useAppNavItems(): {
    platformNavItems: MainNavItem[];
    adminNavItems: MainNavItem[];
} {
    const { t } = useTranslation();
    const { can } = useCan();

    return useMemo(() => {
        const platformNavItems: MainNavItem[] = [
            {
                title: t("nav.dashboard"),
                href: dashboard(),
                icon: House,
            },
            {
                title: t("nav.organizations"),
                href: organizationsIndex(),
                icon: Building2,
                activePrefix: "/organizations",
            },
            {
                title: t("nav.settings"),
                href: editProfile(),
                icon: Settings,
                activePrefix: "/settings",
            },
        ];

        const adminNavItems: MainNavItem[] = [
            ...(can(PermissionEnum.CanShowUsers)
                ? [
                      {
                          title: t("nav.users"),
                          href: adminUsersIndex(),
                          icon: Users,
                          activePrefix: "/admin/users",
                      } satisfies MainNavItem,
                  ]
                : []),
            ...(can(PermissionEnum.CanShowGroups)
                ? [
                      {
                          title: t("nav.groups"),
                          href: adminGroupsIndex(),
                          icon: UsersRound,
                          activePrefix: "/admin/groups",
                      } satisfies MainNavItem,
                  ]
                : []),
            ...(can(PermissionEnum.CanShowApplications)
                ? [
                      {
                          title: t("nav.applications"),
                          href: adminApplicationsIndex(),
                          icon: AppWindow,
                          activePrefix: "/admin/applications",
                      } satisfies MainNavItem,
                  ]
                : []),
            ...(can(PermissionEnum.CanShowActivityLogs)
                ? [
                      {
                          title: t("nav.activityLog"),
                          href: adminActivityLogsIndex(),
                          icon: ScrollText,
                          activePrefix: "/admin/activity-logs",
                      } satisfies MainNavItem,
                  ]
                : []),
            ...(can(PermissionEnum.CanShowAgents)
                ? [
                      {
                          title: t("nav.agents"),
                          href: adminAgentsIndex(),
                          icon: Bot,
                          activePrefix: "/admin/agents",
                      } satisfies MainNavItem,
                  ]
                : []),
        ];

        return { platformNavItems, adminNavItems };
    }, [can, t]);
}
