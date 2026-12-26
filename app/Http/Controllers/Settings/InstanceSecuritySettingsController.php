<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateInstanceSecuritySettingsRequest;
use App\Services\SecondFactorAvailabilityService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\SignaculumStepUpActionService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Authentication & security: the fleet password policy, login rate limit, lockout
 * and required two-factor authentication. Excubia's SSO section is left out: Signaculum is the
 * identity provider and has no upstream IdP in v1. Instance admins only (SettingPolicy).
 */
final class InstanceSecuritySettingsController extends Controller
{
    use LogsInstanceSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly SecondFactorAvailabilityService $secondFactorAvailabilityService,
    ) {}

    /**
     * `unavailableSecondFactor` is set when `config/fortify.php` enables no second-factor
     * method (#169), so the admin sees which organisations' members are refused at
     * `/oauth/authorize` before one of them reports it.
     */
    public function edit(): Response
    {
        $settingsRevision = $this->settings->revision();
        $instance = $this->settings->forEditOnly([
            'password_policy',
            'breach_check',
            'login_max_attempts',
            'login_lockout_threshold',
            'login_lockout_minutes',
            'two_factor_required',
            'email_code_login_enabled',
        ]);

        return Inertia::render('settings/authentication-security', [
            'settingsRevision' => $settingsRevision,
            'instance' => $instance,
            'passwordGuidance' => $this->settings->passwordGuidance(),
            'unavailableSecondFactor' => $this->secondFactorAvailabilityService->isAnyMethodEnabled() ? null : [
                'mfaRequiredOrganisationNames' => $this->secondFactorAvailabilityService->unsatisfiableOrganisationNames(),
            ],
        ]);
    }

    public function update(UpdateInstanceSecuritySettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $revision = $request->attributes->get(SignaculumStepUpActionService::SECURITY_SETTINGS_REVISION);
        $this->saveSettingsForm($request, $this->settings, $values, is_int($revision) ? $revision : null);
        $this->logInstanceSettingsUpdate($request, 'security', $values);

        return to_route('instance.security.edit');
    }
}
