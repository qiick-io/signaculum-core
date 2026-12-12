import type { ProjectAppearance } from '@/types/appearance';
import type { Auth } from '@/types/auth';
import type { SharedInstanceSettings } from '@/types/instance-settings';
import type { FlashToast } from '@/types/ui';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            locale: string;
            availableLocales: Record<string, string>;
            instanceSettings: SharedInstanceSettings;
            /** Length guidance of the password policy, shown under new-password fields. */
            passwordGuidance: string;
            /** The minimum length of that policy, for the strength meter. */
            passwordMinLength: number;
            projectAppearance: ProjectAppearance;
            sidebarOpen: boolean;
            /** Release line for the NavUser version footer. */
            appVersion: string;
            /** Short commit or label when the deploy supplies APP_BUILD. */
            appBuild: { id: string; url?: string } | null;
            /** In-app notification centre badge (refreshed on navigation). */
            notifications: { unread_count: number };
            [key: string]: unknown;
        };
        flashDataType: {
            toast?: FlashToast;
            plain_text_api_key?: string | null;
            issued_api_key?: {
                name: string;
                reason: 'created' | 'rotated';
                previous_secret_valid_until?: string | null;
            } | null;
        };
    }
}
