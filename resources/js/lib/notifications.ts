import {
    createNotificationsSource,
    defaultNotificationItem,
} from '@/lib/notifications-api';
import type {
    DatabaseNotificationRow,
    NotificationItem,
} from '@/lib/notifications-api';
import notifications from '@/routes/notifications';

/**
 * Maps a stored notification to the drawer item. Signaculum notifications store
 * `title` / `body` / `url` for `defaultNotificationItem`.
 */
function toNotificationItem(row: DatabaseNotificationRow): NotificationItem {
    return defaultNotificationItem(row);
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
