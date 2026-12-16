import { toast } from '@/lib/toast';
import type { FlashToast } from '@/types/ui';

type ToastChannel = typeof toast;

type FlashAnnouncement = {
    type: FlashToast['type'];
    message: string;
    id?: string;
};

/**
 * Reads toast and legacy success/error/warning payloads from one Inertia flash
 * delivery (notifications.md FB1). Legacy keys stay supported.
 */
export function flashAnnouncementsFromEventDetail(
    detail: unknown,
): FlashAnnouncement[] {
    if (detail === null || typeof detail !== 'object') {
        return [];
    }

    const flash = (detail as { flash?: unknown }).flash;

    if (flash === null || typeof flash !== 'object') {
        return [];
    }

    const announcements: FlashAnnouncement[] = [];
    const flashToast = (flash as { toast?: unknown }).toast;

    if (flashToast !== null && typeof flashToast === 'object') {
        const type = (flashToast as { type?: unknown }).type;
        const message = (flashToast as { message?: unknown }).message;
        const id = (flashToast as { id?: unknown }).id;

        if (
            (type === 'success' ||
                type === 'info' ||
                type === 'warning' ||
                type === 'error') &&
            typeof message === 'string' &&
            message.length > 0
        ) {
            announcements.push({
                type,
                message,
                id: typeof id === 'string' && id !== '' ? id : undefined,
            });
        }
    }

    const success = (flash as { success?: unknown }).success;
    const error = (flash as { error?: unknown }).error;
    const warning = (flash as { warning?: unknown }).warning;

    if (typeof success === 'string' && success.length > 0) {
        announcements.push({ type: 'success', message: success });
    }

    if (typeof error === 'string' && error.length > 0) {
        announcements.push({ type: 'error', message: error });
    }

    if (typeof warning === 'string' && warning.length > 0) {
        announcements.push({ type: 'warning', message: warning });
    }

    return announcements;
}

/**
 * Announces one flash delivery. Dedupes only by toast delivery id across the
 * app lifetime; ID-less legacy messages always announce (never by text).
 */
export function announceFlashDelivery(
    detail: unknown,
    consumedDeliveryIds: Set<string>,
    toastChannel: ToastChannel = toast,
): FlashAnnouncement[] {
    const announced: FlashAnnouncement[] = [];

    for (const announcement of flashAnnouncementsFromEventDetail(detail)) {
        if (announcement.id !== undefined) {
            if (consumedDeliveryIds.has(announcement.id)) {
                continue;
            }

            consumedDeliveryIds.add(announcement.id);
        }

        toastChannel[announcement.type](announcement.message);
        announced.push(announcement);
    }

    return announced;
}
