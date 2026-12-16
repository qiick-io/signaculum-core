import { describe, expect, it, vi } from 'vite-plus/test';
import { announceFlashDelivery } from './flash-delivery';

describe('announceFlashDelivery', () => {
    it('dedupes by delivery id for the lifetime of the consumed set (FB1)', () => {
        const toastChannel = {
            success: vi.fn(),
            error: vi.fn(),
            warning: vi.fn(),
            info: vi.fn(),
        };
        const consumed = new Set<string>();

        announceFlashDelivery(
            {
                flash: {
                    toast: { type: 'success', message: 'Saved', id: 'A' },
                },
            },
            consumed,
            toastChannel as never,
        );
        announceFlashDelivery(
            {
                flash: {
                    toast: { type: 'success', message: 'Saved', id: 'A' },
                },
            },
            consumed,
            toastChannel as never,
        );
        announceFlashDelivery(
            {
                flash: {
                    toast: { type: 'success', message: 'Saved', id: 'B' },
                },
            },
            consumed,
            toastChannel as never,
        );
        announceFlashDelivery(
            {
                flash: {
                    toast: { type: 'success', message: 'Saved', id: 'A' },
                },
            },
            consumed,
            toastChannel as never,
        );

        expect(toastChannel.success).toHaveBeenCalledTimes(2);
        expect(toastChannel.success).toHaveBeenNthCalledWith(1, 'Saved');
        expect(toastChannel.success).toHaveBeenNthCalledWith(2, 'Saved');
    });

    it('always announces legacy ID-less success flashes with identical text', () => {
        const toastChannel = {
            success: vi.fn(),
            error: vi.fn(),
            warning: vi.fn(),
            info: vi.fn(),
        };
        const consumed = new Set<string>();

        announceFlashDelivery(
            { flash: { success: 'Saved' } },
            consumed,
            toastChannel as never,
        );
        announceFlashDelivery(
            { flash: { success: 'Saved' } },
            consumed,
            toastChannel as never,
        );

        expect(toastChannel.success).toHaveBeenCalledTimes(2);
    });
});
