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
    activity_retention_days: number;
    default_language: string;
    default_appearance: DefaultAppearance;
    password_min_length: number;
    password_require_mixed_case: boolean;
    password_require_numbers: boolean;
    password_require_symbols: boolean;
    password_reject_compromised: boolean;
    /**
     * Exact fleet alias when the discrete flags match weak/medium/strong; null when custom.
     * UI edits discrete flags only.
     */
    password_policy?: 'weak' | 'medium' | 'strong' | null;
    login_max_attempts: number;
    login_lockout_threshold: number;
    login_lockout_minutes: number;
    two_factor_required: boolean;
    email_code_login_enabled: boolean;
};
