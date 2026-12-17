import { describe, expect, it } from 'vite-plus/test';
import { firstInertiaError } from './first-inertia-error';

describe('firstInertiaError', () => {
    it('returns the first non-empty validation message', () => {
        expect(
            firstInertiaError(
                { confirmation: '', group: 'Cannot delete.' },
                'fallback',
            ),
        ).toBe('Cannot delete.');
    });

    it('returns the fallback when the bag has no messages', () => {
        expect(firstInertiaError({}, 'fallback')).toBe('fallback');
    });
});
