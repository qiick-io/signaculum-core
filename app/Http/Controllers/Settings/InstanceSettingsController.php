<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsInstanceSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateInstanceSettingsRequest;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → General: the instance name, description, bug report link and activity
 * retention, as Excubia's project settings. Instance admins only (SettingPolicy).
 */
final class InstanceSettingsController extends Controller
{
    use LogsInstanceSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function edit(ActivityRetentionService $retention): Response
    {
        return Inertia::render('settings/general', [
            'settingsRevision' => $this->settings->revision(),
            'instance' => $this->settings->forEditOnly([
                'app_name',
                'description',
                'report_bug_url',
                'activity_keep_latest',
                'activity_retention_days',
                'activity_max_rows',
            ]),
            'activityRetention' => $retention->floors() + ['lastPurge' => $retention->lastPurge()],
            'activityRetentionReadiness' => Inertia::defer(fn (): array => $retention->readiness()),
        ]);
    }

    public function update(UpdateInstanceSettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $this->logInstanceSettingsUpdate($request, 'general', $values);

        return to_route('instance.edit');
    }
}
