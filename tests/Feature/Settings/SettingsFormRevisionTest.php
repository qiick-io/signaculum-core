<?php

declare(strict_types=1);

use App\Enums\EmailTemplateTypeEnum;
use App\Services\LdapSettingsService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;

beforeEach(function (): void {
    $this->withIdentityConfirmationFixture()->withSession(['auth.password_confirmed_at' => time()]);
});

dataset('settings forms', [
    'general' => ['instance.edit', 'instance.update', ['app_name' => 'Acme', 'activity_keep_latest' => 10000, 'activity_retention_days' => 365, 'activity_max_rows' => null]],
    'localization' => ['instance.localization.edit', 'instance.localization.update', ['default_language' => 'de']],
    'authentication & security' => ['instance.security.edit', 'instance.security.update', [
        'password_policy' => 'strong', 'breach_check' => '0', 'login_max_attempts' => 3, 'login_lockout_threshold' => 5,
        'login_lockout_minutes' => 15, 'two_factor_required' => '0', 'email_code_login_enabled' => '0',
    ]],
    'appearance' => ['appearance.edit', 'appearance.update', ['default_appearance' => 'dark']],
    'mail' => ['settings.mail.edit', 'settings.mail.update', ['templates' => array_fill_keys(
        EmailTemplateTypeEnum::values(), array_fill_keys(['en', 'it', 'de'], ['subject' => 'Acme', 'body' => '', 'action_label' => '']),
    )]],
]);

it('refuses to overwrite settings that changed after the form was opened', function (string $editRoute, string $updateRoute, array $payload): void {
    $store = app(SettingsContract::class);
    $this->actingAs(instanceAdmin());
    $openedRevision = $this->get(route($editRoute))->assertOk()->inertiaProps('settingsRevision');
    expect($openedRevision)->toBe($store->revision('app'));

    // Another administrator saves meanwhile.
    app(SettingsRepositoryService::class)->save(['app_name' => 'Saved by someone else']);
    $changedRevision = $store->revision('app');

    $this->put(route($updateRoute), [...$payload, 'settings_revision' => $openedRevision])
        ->assertSessionHasErrors(['settings_revision' => 'The settings changed after you opened this page. Reload the page, check the values and save again.']);
    expect($store->revision('app'))->toBe($changedRevision);

    // After a reload the form carries the new revision.
    $this->put(route($updateRoute), [...$payload, 'settings_revision' => (string) $changedRevision])->assertSessionHasNoErrors();
    expect($store->revision('app'))->toBeGreaterThan($changedRevision);
})->with('settings forms');

it('keeps an open settings form valid after a directory sync', function (): void {
    $store = app(SettingsContract::class);
    $ldap = app(LdapSettingsService::class);
    // Releases before this one stored the time of the last sync with the LDAP options.
    app(SettingsRepositoryService::class)->save(['ldap' => [...LdapSettingsService::defaults(), 'last_synced_at' => '2026-12-01T00:00:00+00:00']]);
    $revision = $store->revision('app');
    $options = DB::table('settings')->where('key', 'ldap')->value('value');
    expect($ldap->lastSyncedAt())->toBe('2026-12-01T00:00:00+00:00');

    $ldap->markSyncedAt('2026-12-25T10:00:00+01:00');

    expect($ldap->lastSyncedAt())->toBe('2026-12-25T09:00:00+00:00')
        ->and($ldap->forEdit()['last_synced_at'])->toBe('2026-12-25T09:00:00+00:00')
        ->and($store->revision('app'))->toBe($revision)
        ->and(DB::table('settings')->where('key', 'ldap')->value('value'))->toBe($options);
});
