<?php

declare(strict_types=1);

use App\Services\SettingsRepositoryService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Models\Setting;

/**
 * Shared settings add an organisation discriminator to their natural key.
 * SettingsRepositoryService public signatures stay flat-keyed (#192 / #211).
 */
test('settings table ships with the scoped shape', function (): void {
    expect(Schema::hasColumns('settings', ['scope', 'scope_id', 'group', 'key', 'value']))->toBeTrue();
});

test('settings isolate an organisation scope while rejecting duplicate instance rows', function () {
    $now = now('UTC');
    $setting = ['group' => 'app', 'key' => 'scope_probe', 'value' => 'true', 'created_at' => $now, 'updated_at' => $now];
    $instance = [...$setting, 'scope' => 'instance', 'scope_id' => '', 'organisation_id' => null];
    DB::table('settings')->insert($instance);

    expect(fn () => DB::transaction(fn () => DB::table('settings')->insert($instance)))
        ->toThrow(UniqueConstraintViolationException::class);

    $userId = (string) str()->uuid();
    foreach ([(string) str()->uuid(), (string) str()->uuid()] as $organisationId) {
        DB::table('settings')->insert([...$setting, 'scope' => 'user', 'scope_id' => $userId, 'organisation_id' => $organisationId]);
    }

    expect(DB::table('settings')->where('scope_id', $userId)->count())->toBe(2);
});

test('settings repository still reads and writes through the public API', function (): void {
    $settings = app(SettingsRepositoryService::class);

    $settings->save([
        'app_name' => 'Scoped Instance',
        'login_max_attempts' => 7,
    ]);

    $fresh = app(SettingsRepositoryService::class);

    expect($fresh->appName())->toBe('Scoped Instance')
        ->and($fresh->all()['login_max_attempts'])->toBe(7);

    $row = Setting::query()
        ->where('scope', 'instance')
        ->where('scope_id', '')
        ->where('group', 'app')
        ->where('key', 'app_name')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row?->value)->toBe('Scoped Instance');
});
