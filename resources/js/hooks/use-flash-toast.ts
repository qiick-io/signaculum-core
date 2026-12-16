import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { toast } from '@/lib/toast';
import type { FlashToast } from '@/types/ui';

/**
 * Surfaces Inertia `flash.toast` payloads through the shared `@/lib/toast` channels.
 * Dedupes by flash delivery identity (ADR 0021 / docs/notifications.md FB1), not by text.
 */
export function useFlashToast(): void {
    const lastDeliveryId = useRef<string>('');

    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const flashToast = flash?.toast as FlashToast | undefined;

            if (!flashToast) {
                return;
            }

            const deliveryId =
                typeof flashToast.id === 'string' && flashToast.id !== ''
                    ? flashToast.id
                    : `${flashToast.type}|${flashToast.message}`;

            if (deliveryId === lastDeliveryId.current) {
                return;
            }

            lastDeliveryId.current = deliveryId;

            toast[flashToast.type](flashToast.message);
        });
    }, []);
}
