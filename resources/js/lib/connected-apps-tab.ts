import type { KeyboardEvent } from 'react';

/**
 * Space must activate a Link-backed tab the same way Enter does. Radix selection
 * alone would change aria-selected without navigating (WAI-ARIA Tabs).
 */
export function activateLinkedTabOnSpace(
    event: KeyboardEvent<HTMLAnchorElement>,
): void {
    if (event.key !== ' ' && event.key !== 'Spacebar') {
        return;
    }

    event.preventDefault();
    event.currentTarget.click();
}
