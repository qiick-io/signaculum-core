import { getInitialPageFromDOM } from '@inertiajs/core';
import i18n from 'i18next';
import {
    createNotificationsSource,
    unknownNotificationItem,
} from '@/lib/notifications-api';
import type {
    DatabaseNotificationRow,
    NotificationItem,
} from '@/lib/notifications-api';
import { formatDateTime } from '@/lib/format';
import notifications from '@/routes/notifications';

const SECOND_FACTOR_TYPE =
    'App\\Notifications\\SecondFactorChangedNotification';
const API_KEY_EXPIRING_TYPE = 'App\\Notifications\\ApiKeyExpiringNotification';

const SECOND_FACTOR_CHANGES = new Set([
    'two_factor_enabled',
    'two_factor_confirmed',
    'two_factor_replaced',
    'two_factor_disabled',
    'recovery_codes_regenerated',
    'passkey_registered',
    'passkey_deleted',
]);

type SharedNotificationProps = {
    name?: unknown;
    auth?: { user?: { timezone?: string | null } };
};

/**
 * Current shared Inertia props outside React. `@inertiajs/core` keeps the live
 * page on `history.state` after the first visit; the DOM script is the bootstrap.
 * (`page` is not a public export in Inertia 3.11.)
 */
function sharedProps(): SharedNotificationProps {
    if (typeof window !== 'undefined') {
        const fromHistory = (
            window.history.state as {
                page?: { props?: SharedNotificationProps };
            } | null
        )?.page?.props;

        if (fromHistory) {
            return fromHistory;
        }
    }

    return (
        getInitialPageFromDOM<{ props: SharedNotificationProps }>('app')
            ?.props ?? {}
    );
}

/**
 * Account IANA zone from shared Inertia props (browser zone when unset).
 */
function accountTimeZone(): string | null {
    return sharedProps().auth?.user?.timezone ?? null;
}

/**
 * Instance display name from shared Inertia props.
 */
function appName(): string {
    const name = sharedProps().name;

    return typeof name === 'string' && name !== '' ? name : 'Signaculum';
}

/**
 * Pre-Wave-2 rows stored server-localised `title` / `body` / `url`. Keep them
 * readable until they age out of the feed.
 */
function legacyTitleBodyItem(
    row: DatabaseNotificationRow,
): NotificationItem | null {
    const { title, body, url } = row.data;

    if (typeof title !== 'string' || title === '') {
        return null;
    }

    return {
        id: row.id,
        title,
        body: typeof body === 'string' ? body : undefined,
        link: typeof url === 'string' ? url : null,
        time: row.created_at,
        isRead: row.read_at !== null,
    };
}

function secondFactorItem(row: DatabaseNotificationRow): NotificationItem {
    const change = row.data.change;

    if (typeof change !== 'string' || !SECOND_FACTOR_CHANGES.has(change)) {
        return legacyTitleBodyItem(row) ?? unknownNotificationItem(row);
    }

    const url = row.data.url;

    return {
        id: row.id,
        title: i18n.t('notifications.secondFactor.changed', {
            app: appName(),
        }),
        body: i18n.t(`notifications.secondFactor.changes.${change}`),
        link: typeof url === 'string' ? url : null,
        time: row.created_at,
        isRead: row.read_at !== null,
    };
}

function apiKeyExpiringItem(row: DatabaseNotificationRow): NotificationItem {
    const { name, prefix, expires_at: expiresAt, url } = row.data;

    if (
        typeof name !== 'string' ||
        typeof prefix !== 'string' ||
        typeof expiresAt !== 'string'
    ) {
        return legacyTitleBodyItem(row) ?? unknownNotificationItem(row);
    }

    const formattedExpiry = formatDateTime(
        expiresAt,
        { dateStyle: 'medium' },
        i18n.language,
        accountTimeZone(),
    );

    return {
        id: row.id,
        title: i18n.t('notifications.apiKeyExpiring.subject', { name }),
        body: i18n.t('notifications.apiKeyExpiring.intro', {
            name,
            prefix,
            app: appName(),
            date: formattedExpiry,
        }),
        link: typeof url === 'string' ? url : null,
        time: row.created_at,
        isRead: row.read_at !== null,
    };
}

/**
 * Maps a stored notification to the drawer item. Known types render localised
 * copy from typed fields; unknown types never fall through `defaultNotificationItem`.
 */
function toNotificationItem(row: DatabaseNotificationRow): NotificationItem {
    if (row.type === SECOND_FACTOR_TYPE) {
        return secondFactorItem(row);
    }

    if (row.type === API_KEY_EXPIRING_TYPE) {
        return apiKeyExpiringItem(row);
    }

    return unknownNotificationItem(row);
}

/** The notification centre's server calls, created once for the sidebar bell. */
export const notificationsSource = createNotificationsSource(
    {
        index: notifications.index(),
        unreadCount: notifications.unreadCount(),
        read: notifications.read(),
        unread: notifications.unread(),
    },
    toNotificationItem,
);
