<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\User;
use App\Rules\BrandingImageRule;
use App\Services\BrandingStorageService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Qiick\Audit\Models\Activity;

it('keeps self-deletion from leaving an organisation with members and no owner', function (): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner);
    organisationMembershipFixture([
        'organisation_id' => $organisation->id,
        'user_id' => User::factory()->inactive()->create()->id,
        'roles' => ['owner'],
    ]);

    if (method_exists($this, 'withIdentityConfirmationFixture')) {
        $this->withIdentityConfirmationFixture();
    }

    $this->actingAs($owner)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrors('password');

    $this->assertAuthenticatedAs($owner);
    expect($organisation->users()->count())->toBe(2);
});

it('bounds both organisation member lists by page', function (): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner);

    foreach (User::factory()->count(10)->create() as $user) {
        organisationMembershipFixture([
            'organisation_id' => $organisation->id,
            'user_id' => $user->id,
            'roles' => ['member'],
        ]);
    }

    $this->actingAs($owner)
        ->get(route('organisations.show', ['organisation' => $organisation, 'per_page' => 10, 'page' => 2]))
        ->assertOk()->assertInertia(fn ($page) => $page->has('members.data', 1)->where('members.total', 11));

    ['plain' => $token] = adminApiKey([ApiKeyScopeEnum::OrganisationsRead->value]);

    $this->withToken($token)->getJson(route('api.v1.organisations.memberships.index', [
        'organisation' => $organisation,
        'per_page' => 10,
        'page' => 2,
    ]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 11)->assertHeader('Link');
});

it('loads bounded member options on demand', function (): void {
    $staff = instanceAdmin();
    User::factory()->count(21)->create(['first_name' => 'Selectable']);

    $this->actingAs($staff)->get(route('admin.groups.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->missing('users'));
    $this->getJson(route('admin.groups.member-options', ['search' => 'Selectable']))
        ->assertOk()->assertJsonCount(20, 'data');
});

it('leaves the previous branding asset available when publishing a replacement fails', function (): void {
    config(['filesystems.default' => 'public']);
    $legacy = Storage::fake('local');
    $configured = Storage::fake('public');
    $previous = 'branding/previous.png';
    $legacy->put($previous, 'original');
    $storage = app(BrandingStorageService::class);
    $upload = UploadedFile::fake()->image('replacement.png');

    expect(fn () => $storage->replace('branding', ['logo' => $previous], ['logo' => $upload], [], function (array $paths) use ($legacy, $configured, $previous): void {
        $legacy->assertExists($previous);
        $configured->assertExists($paths['logo']);

        throw new RuntimeException('Simulated settings write failure.');
    }))->toThrow(RuntimeException::class, 'Simulated settings write failure.');

    $legacy->assertExists($previous);
    expect($configured->allFiles())->toBe([]);

    $paths = $storage->replace('branding', ['logo' => $previous], ['logo' => $upload], [], fn () => null);
    $configured->assertExists($paths['logo']);
    $legacy->assertMissing($previous);
});

it('refuses an image with a JPEG header but no readable dimensions', function (): void {
    $header = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
    $file = UploadedFile::fake()->createWithContent('incomplete.jpg', $header);

    expect($file->getMimeType())->toBe('image/jpeg')
        ->and(Validator::make(['logo' => $file], ['logo' => [new BrandingImageRule]])->fails())->toBeTrue();
});

it('applies the same email-code allowance across requesting addresses', function (): void {
    app(SettingsRepositoryService::class)->save(['email_code_login_enabled' => true]);

    for ($address = 1; $address <= 5; $address++) {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$address])
            ->post(route('login.email-code.store'), ['email' => 'inbox@example.test'])
            ->assertRedirect();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])
        ->post(route('login.email-code.store'), ['email' => 'inbox@example.test'])
        ->assertTooManyRequests();
});

it('erases logout audit metadata and the previous account profile', function (): void {
    $user = User::factory()->create(['email' => 'erased-account@example.test', 'remember_token' => 'test-remember-token']);
    if (method_exists($this, 'withIdentityConfirmationFixture')) {
        $this->withIdentityConfirmationFixture();
    }

    $this->actingAs($user)->withHeader('User-Agent', 'Erasure regression browser')
        ->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect();

    $logout = Activity::query()->where('event', 'logout')->firstOrFail();
    expect(json_encode($logout->properties))->not->toContain('Erasure regression browser');
    expect(Activity::query()->where('event', 'updated')->get()->toJson())->not->toContain('erased-account@example.test');
});

it('deletes organisation overlays from the configured and legacy disks after offboarding', function (): void {
    config(['filesystems.default' => 'public']);
    $configured = Storage::fake('public');
    $legacy = Storage::fake('local');
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner);
    $directory = 'branding/organisations/'.$organisation->id;
    $configured->put($directory.'/logo.png', 'configured');
    $legacy->put($directory.'/dark.png', 'legacy');
    $organisation->forceFill(['logo_path' => $directory.'/logo.png', 'logo_dark_path' => $directory.'/dark.png'])->save();

    if (method_exists($this, 'withIdentityConfirmationFixture')) {
        $this->withIdentityConfirmationFixture();
    }

    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    $configured->assertMissing($directory.'/logo.png');
    $legacy->assertMissing($directory.'/dark.png');
});

it('leaves the unused signed storage routes unregistered', function (): void {
    expect(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();
});
