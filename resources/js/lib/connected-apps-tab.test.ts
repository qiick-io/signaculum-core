import { describe, expect, it, vi } from 'vite-plus/test';
import { activateLinkedTabOnSpace } from './connected-apps-tab';

describe('activateLinkedTabOnSpace', () => {
    it('clicks the focused link on Space', () => {
        const click = vi.fn();
        const preventDefault = vi.fn();

        activateLinkedTabOnSpace({
            key: ' ',
            preventDefault,
            currentTarget: { click },
        } as never);

        expect(preventDefault).toHaveBeenCalledTimes(1);
        expect(click).toHaveBeenCalledTimes(1);
    });

    it('ignores keys other than Space', () => {
        const click = vi.fn();
        const preventDefault = vi.fn();

        activateLinkedTabOnSpace({
            key: 'Enter',
            preventDefault,
            currentTarget: { click },
        } as never);

        expect(preventDefault).not.toHaveBeenCalled();
        expect(click).not.toHaveBeenCalled();
    });
});
