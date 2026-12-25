/**
 * FE mirrors of the backend `max:` validation rules (the backend is the source of truth).
 */
export const STRING_LIMITS = {
    SEARCH: 255,
    NAME: 255,
    /** A first or a last name: both and a space fit in 255 characters. */
    PERSON_NAME: 127,
    DESCRIPTION: 2000,
    EMAIL: 255,
    URL: 2048,
} as const;
