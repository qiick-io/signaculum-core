import type { ReactNode } from 'react';
import type { BreadcrumbItem } from '@/types/navigation';

/** Props for authenticated app layouts (header or sidebar variant). */
export type AppLayoutProps = {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    headerActions?: ReactNode;
};

/** Toast flashed by the server with `Inertia::flash('toast', ...)`. */
export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
    /** Unique per redirect delivery so identical text from separate actions both announce. */
    id?: string;
};

/** Props for guest/auth marketing-style layouts. */
export type AuthLayoutProps = {
    children?: ReactNode;
    name?: string;
    title?: string;
    description?: string;
};
