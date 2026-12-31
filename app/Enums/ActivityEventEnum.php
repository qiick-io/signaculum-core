<?php

declare(strict_types=1);

namespace App\Enums;

use Qiick\Settings\Data\SettingChangeData;

/**
 * Activity-log event names offered by the activity log filter: Spatie's model events plus the
 * manual events written for auth, second-factor changes, consent, token revocation, secret
 * rotation, organisation MFA, settings, API keys, agents and access grants.
 *
 * Every case needs an `activityLog.events.<value>` label in each locale file
 * (tests/Feature/Admin/ActivityEventLabelsTest.php).
 */
enum ActivityEventEnum: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Login = 'login';
    case IdentityConfirmation = 'identity_confirmation';
    case Logout = 'logout';
    case Failed = 'failed';
    case Locked = 'locked';
    case Unlocked = 'unlocked';
    case TwoFactorEnabled = 'two_factor_enabled';
    case TwoFactorConfirmed = 'two_factor_confirmed';
    case TwoFactorReplaced = 'two_factor_replaced';
    case TwoFactorDisabled = 'two_factor_disabled';
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    case PasskeyRegistered = 'passkey_registered';
    case PasskeyDeleted = 'passkey_deleted';
    case SettingsUpdated = 'settings_updated';
    case SettingsCleared = SettingChangeData::CLEARED;
    case ConsentGranted = 'consent_granted';
    case TokenRevoked = 'token_revoked';
    case SecretRotated = 'secret_rotated';
    case Rotated = 'rotated';
    case Revoked = 'revoked';
    case Suspended = 'suspended';
    case OrganisationCreated = 'organisation_created';
    case OrganisationUpdated = 'organisation_updated';
    case OrganisationDeleted = 'organisation_deleted';
    case OrganisationSettingsDeleted = 'organisation_settings_deleted';
    case OrganisationMemberAdded = 'organisation_member_added';
    case OrganisationMemberRemoved = 'organisation_member_removed';
    case OrganisationMemberRolesUpdated = 'organisation_member_roles_updated';
    case OrganisationInvitationCreated = 'organisation_invitation_created';
    case OrganisationInvitationResent = 'organisation_invitation_resent';
    case OrganisationInvitationAccepted = 'organisation_invitation_accepted';
    case OrganisationInvitationRevoked = 'organisation_invitation_revoked';
    case OrganisationMfaRequirementUpdated = 'organisation_mfa_requirement_updated';
    case OrganisationMemberTokensRevoked = 'organisation_member_tokens_revoked';
    case OrganisationMemberBackchannelLogoutDispatched = 'organisation_member_backchannel_logout_dispatched';
    case UserImpersonationStarted = 'user_impersonation_started';
    case UserImpersonationStopped = 'user_impersonation_stopped';
    case UserImpersonationExpired = 'user_impersonation_expired';
    case LdapSyncCompleted = 'ldap_sync_completed';
    case LdapSyncConflict = 'ldap_sync_conflict';
    case ErasureCompleted = 'erasure_completed';
    case ActivityExported = 'activity_exported';
    case ActivityPurged = 'activity_purged';
    // The operations qiick/laravel-access reports to ResourceAccessGovernanceService::record().
    case AccessGranted = 'create';
    case AccessRevoked = 'revoke';
    case AccessBypassed = 'bypass';
    case AccessRegistryActivated = 'activate-registry';
    case AccessErased = 'erase';
    case AccessPruned = 'prune';
    case PrincipalActivated = 'principal-activation';
    case RolesSynchronised = 'role-sync';
    case GroupMembershipChanged = 'group-membership';
    case GroupMemberRemoved = 'group-member-removal';
    case GroupRolesSynchronised = 'group-role-sync';
    case GroupRestored = 'group-restore';
    case GroupDeleted = 'group-delete';
    case GroupForceDeleted = 'group-force-delete';
    case GroupAccessRemoved = 'group-grant-removal';
    case Anonymised = 'anonymised';
    case Restored = 'restored';

    /**
     * The events whose entries hold the invited email.
     *
     * @return list<string>
     */
    public static function withInvitedEmail(): array
    {
        return [self::OrganisationInvitationCreated->value, self::OrganisationInvitationResent->value, self::OrganisationInvitationRevoked->value];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
