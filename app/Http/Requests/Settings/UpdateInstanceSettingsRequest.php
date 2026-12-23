<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\ActivityRetentionService;
use App\Traits\AuthorizesInstanceSettingsTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Qiick\Audit\Audit;

/**
 * Validates Settings → General: instance name, description, bug report link and activity
 * log retention, with the bounds of qiick/laravel-audit.
 */
final class UpdateInstanceSettingsRequest extends FormRequest
{
    use AuthorizesInstanceSettingsTrait;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'app_name' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'report_bug_url' => ['nullable', 'url:http,https', 'max:2048'],
            'activity_keep_latest' => ['required', 'integer', 'min:0'],
            'activity_retention_days' => ['required', 'integer', 'between:'.Audit::retentionPolicy()->minimumAgeDays.','.ActivityRetentionService::MAXIMUM_AGE_DAYS],
            'activity_max_rows' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * Values to store: empty text becomes null.
     *
     * @return array{app_name: string|null, description: string|null, report_bug_url: string|null, activity_keep_latest: int, activity_retention_days: int, activity_max_rows: int|null}
     */
    public function settings(): array
    {
        return [
            'app_name' => $this->string('app_name')->trim()->toString() ?: null,
            'description' => $this->string('description')->trim()->toString() ?: null,
            'report_bug_url' => $this->string('report_bug_url')->trim()->toString() ?: null,
            'activity_keep_latest' => $this->integer('activity_keep_latest'),
            'activity_retention_days' => $this->integer('activity_retention_days'),
            'activity_max_rows' => $this->filled('activity_max_rows') ? $this->integer('activity_max_rows') : null,
        ];
    }
}
