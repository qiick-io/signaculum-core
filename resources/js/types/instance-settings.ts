/** Light/dark/system theme. */
export type DefaultAppearance = 'system' | 'light' | 'dark';

/** Instance settings shared with every page (HandleInertiaRequests). */
export type SharedInstanceSettings = {
    reportBugUrl: string | null;
};

/**
 * Instance settings as edited on the settings pages (SettingsRepositoryService); each page
 * receives a subset. Copied from Excubia's `ProjectSettingsForm`, trimmed to Signaculum.
 */
export type InstanceSettingsForm = {
    app_name: string | null;
    description: string | null;
    report_bug_url: string | null;
    activity_keep_latest: number;
    activity_retention_days: number;
    activity_max_rows: number | null;
    default_language: string;
    default_appearance: DefaultAppearance;
    /** The qiick/laravel-access policy; only `strong` while a password can be the only factor. */
    password_policy: 'strong';
    breach_check: boolean;
    login_max_attempts: number;
    login_lockout_threshold: number;
    login_lockout_minutes: number;
    two_factor_required: boolean;
    email_code_login_enabled: boolean;
};

/** The activity log purge as Settings → General shows it (ActivityRetentionService). */
export type ActivityRetention = {
    minimumAgeDays: number;
    securityMinimumAgeDays: number;
    securityLogNames: string[];
    lastPurge: {
        at: string | null;
        isSuccessful: boolean;
        deletedRows: number | null;
        /** Kept entries that lost their visitor details, and invitations that lost the email; null in older results. */
        clearedRows: number | null;
        clearedInvitationRows: number | null;
        isOverLimit: boolean;
        hasRemainingWork: boolean;
    } | null;
};

/** The result of `audit:check --quick`. */
export type ActivityRetentionReadiness = { isReady: boolean; message: string };
