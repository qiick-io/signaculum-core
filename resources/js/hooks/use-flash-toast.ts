import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { announceFlashDelivery } from '@/lib/flash-delivery';

/**
 * Surfaces Inertia flash toast and legacy success/error/warning payloads.
 * Dedupes by flash delivery identity when present (ADR 0021 / FB1).
 */
export function useFlashToast(): void {
    const consumedDeliveryIds = useRef(new Set<string>());

    useEffect(() => {
        return router.on('flash', (event) => {
            announceFlashDelivery(
                (event as CustomEvent).detail,
                consumedDeliveryIds.current,
            );
        });
    }, []);
}
