/**
 * Per-user command-palette recent pages (app-ui `command-palette.md`). Keyed by
 * public user id (`subject`), never email. Cleared on sign-out.
 */
const RECENT_STORAGE_PREFIX = 'signaculum.palette.recent';

/** Storage key for one signed-in user's recent palette pages. */
export function commandPaletteRecentStorageKey(publicUserId: string): string {
    return `${RECENT_STORAGE_PREFIX}.${publicUserId}`;
}

/**
 * Removes palette recent keys. With no `keptStorageKey`, clears every Signaculum
 * recent key (sign-out). With one, removes every other user's key (and any bare
 * legacy prefix) so a shared browser never shows another account's recents.
 */
export function clearCommandPaletteRecents(keptStorageKey?: string): void {
    try {
        Object.keys(localStorage)
            .filter(
                (storageKey) =>
                    (storageKey === RECENT_STORAGE_PREFIX ||
                        storageKey.startsWith(`${RECENT_STORAGE_PREFIX}.`)) &&
                    storageKey !== keptStorageKey,
            )
            .forEach((storageKey) => localStorage.removeItem(storageKey));
    } catch {
        // Blocked storage holds nothing to clear.
    }
}
