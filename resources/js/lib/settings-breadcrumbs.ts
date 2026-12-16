import type { BreadcrumbItem } from '@/types';

/**
 * Parent Settings crumb links to Account → Profile (settings.md / ADR 0021 N1).
 */
export function settingsBreadcrumbs(
    pageTitle: string,
    pageHref: BreadcrumbItem['href'],
    settingsTitle: string,
    profileHref: BreadcrumbItem['href'],
): BreadcrumbItem[] {
    return [
        { title: settingsTitle, href: profileHref },
        { title: pageTitle, href: pageHref },
    ];
}
