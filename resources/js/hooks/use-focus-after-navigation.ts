import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { focusPageMain } from '@/lib/focus-page-main';

/**
 * Restore lost focus after client-side visits. On a fresh load, preserve the
 * browser's starting focus so the skip link remains the first Tab stop.
 */
export function useFocusAfterNavigation(): void {
    useEffect(() => {
        const removeNavigate = router.on('navigate', ({ detail }) => {
            if (detail.type === 'initial') {
                return;
            }

            window.requestAnimationFrame(() => {
                focusPageMain();
            });
        });

        return () => {
            removeNavigate();
        };
    }, []);
}
