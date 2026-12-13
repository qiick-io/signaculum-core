import {
    createNotificationsSource,
    unknownNotificationItem,
} from '@/lib/notifications-api';
import type {
    DatabaseNotificationRow,
    NotificationItem,
} from '@/lib/notifications-api';
import notifications from '@/routes/notifications';

/**
 * In-app notification classes that store localised `title` / `body` / `url`.
 * Anything else falls through to {@link unknownNotificationItem}.
 */
const TITLE_BODY_URL_TYPES = new Set([
    'App\\Notifications\\SecondFactorChangedNotification',
    'App\\Notifications\\ApiKeyExpiringNotification',
]);

/**
 * Maps a stored notification to the drawer item. Known Signaculum types keep
 * their server-localised title, body and link; unknown types never fall back
 * through `defaultNotificationItem`.
 */
function toNotificationItem(row: DatabaseNotificationRow): NotificationItem {
    if (!TITLE_BODY_URL_TYPES.has(row.type)) {
        return unknownNotificationItem(row);
    }

    const { title, body, url } = row.data;

    return {
        id: row.id,
        title: typeof title === 'string' ? title : '',
        body: typeof body === 'string' ? body : undefined,
        link: typeof url === 'string' ? url : null,
        time: row.created_at,
        isRead: row.read_at !== null,
    };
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
