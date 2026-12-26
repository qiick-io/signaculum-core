<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings\Concerns;

use App\Services\SettingsRepositoryService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Qiick\Settings\StaleSettingException;

/** Saves a settings form only while the settings are still the ones the form was opened with. */
trait SavesSettingsFormTrait
{
    /**
     * A caller may also supply the revision used to decide whether the action required step-up.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException when the settings changed after the form was opened
     */
    private function saveSettingsForm(Request $request, SettingsRepositoryService $settings, array $values, ?int $requestRevision = null): void
    {
        // The settings package refuses a revision without values.
        $hasRevision = $values !== [] && $request->has('settings_revision');
        $revision = $hasRevision ? $request->integer('settings_revision') : $requestRevision;

        try {
            if ($requestRevision !== null && $requestRevision !== $revision) {
                throw new StaleSettingException;
            }

            $settings->save($values, $revision);
        } catch (StaleSettingException) {
            throw ValidationException::withMessages([
                'settings_revision' => __('The settings changed after you opened this page. Reload the page, check the values and save again.'),
            ]);
        }
    }
}
