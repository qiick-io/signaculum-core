<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Logo and favicon uploads, copied from Excubia: stored on the local disk, served publicly,
 * removable.
 */
beforeEach(function () {
    Storage::fake('local');
});

function brandingPayload(array $overrides = []): array
{
    return ['theme_preset' => 'ciclamino', 'default_appearance' => 'system', ...$overrides];
}

function brandingManager(): User
{
    return User::factory()->instanceAdmin()->create();
}

it('uploads a logo and a favicon, shares their URLs and serves them publicly', function () {
    $manager = brandingManager();

    $this->actingAs($manager)
        ->put(route('appearance.update'), brandingPayload([
            'project_logo' => UploadedFile::fake()->image('logo.png', 64, 64),
            'public_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ]))
        ->assertRedirect(route('appearance.edit'));

    $settings = app(SettingsRepositoryService::class);
    $logo = $settings->all()['project_logo'];

    Storage::disk('local')->assertExists($logo);
    expect($settings->brandingUrls()['logoUrl'])->toStartWith(route('branding.show', 'logo'))
        ->and($settings->brandingUrls()['logoDarkUrl'])->toBeNull();

    $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('projectAppearance.logoUrl', $settings->brandingUrls()['logoUrl'])
        ->where('projectAppearance.faviconUrl', $settings->brandingUrls()['faviconUrl']));

    auth()->logout();

    $this->get(route('branding.show', 'logo'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy');
    $this->get(route('branding.show', 'logo-dark'))->assertNotFound();
    $this->get('/login')->assertSee($settings->brandingUrls()['faviconUrl'], false);
});

it('replaces and removes branding files, deleting the old ones', function () {
    $manager = brandingManager();

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload([
        'project_logo' => UploadedFile::fake()->image('first.png'),
    ]));
    $first = app(SettingsRepositoryService::class)->all()['project_logo'];

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload([
        'project_logo' => UploadedFile::fake()->image('second.png'),
    ]));
    $second = app(SettingsRepositoryService::class)->all()['project_logo'];

    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($second);

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload(['remove_files' => ['project_logo']]));

    Storage::disk('local')->assertMissing($second);
    expect(app(SettingsRepositoryService::class)->brandingUrls()['logoUrl'])->toBeNull();
});

it('keeps the saved files when the form is saved without uploads', function () {
    $manager = brandingManager();

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload([
        'public_favicon' => UploadedFile::fake()->image('favicon.png'),
    ]));
    $favicon = app(SettingsRepositoryService::class)->all()['public_favicon'];

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload());

    expect(app(SettingsRepositoryService::class)->all()['public_favicon'])->toBe($favicon);
});

it('accepts only small images', function () {
    $this->actingAs(brandingManager())
        ->put(route('appearance.update'), brandingPayload([
            'project_logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'),
            'public_favicon' => UploadedFile::fake()->image('favicon.png')->size(2048),
            'remove_files' => ['users'],
        ]))
        ->assertSessionHasErrors(['project_logo', 'public_favicon', 'remove_files.0']);
});

it('validates branding uploads using the original extension and the file bytes', function (string $filename, string $format) {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
    $contents = match ($format) {
        'png' => UploadedFile::fake()->image('logo.png')->get(),
        'svgz' => gzencode($svg),
        default => $svg,
    };
    $fixture = UploadedFile::fake()->createWithContent($filename, $contents);
    $upload = new UploadedFile($fixture->getPathname(), $filename, 'image/png', null, true);

    $this->actingAs(brandingManager())
        ->put(route('appearance.update'), brandingPayload([
            'project_logo' => $upload,
            'project_logo_dark' => $upload,
            'public_favicon' => $upload,
        ]))
        ->assertSessionHasErrors(['project_logo', 'project_logo_dark', 'public_favicon']);

    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'SVG' => ['brand.svg', 'svg'],
    'SVG with raster name and client MIME' => ['brand.png', 'svg'],
    'compressed SVG' => ['brand.svgz', 'svgz'],
    'compressed SVG with raster name and client MIME' => ['brand.png', 'svgz'],
    'PNG with SVG extension' => ['brand.svg', 'png'],
    'PNG with mismatched raster extension' => ['brand.jpg', 'png'],
]);

it('accepts a real ICO favicon and serves it as an icon', function () {
    $favicon = new UploadedFile(public_path('favicon.ico'), 'favicon.ico', 'application/octet-stream', null, true);

    $this->actingAs(brandingManager())
        ->put(route('appearance.update'), brandingPayload(['public_favicon' => $favicon]))
        ->assertRedirect(route('appearance.edit'))
        ->assertSessionHasNoErrors();

    $this->get(route('branding.show', 'favicon'))->assertOk()
        ->assertHeader('Content-Type', 'image/x-icon')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('ignores stored SVG branding and leaves the settings available for replacement', function () {
    $legacyAssets = [
        'project_logo' => 'branding/legacy.svg',
        'project_logo_dark' => 'branding/legacy-dark.SVG',
        'public_favicon' => 'branding/legacy.svgz',
    ];
    $settings = app(SettingsRepositoryService::class);
    $settings->save($legacyAssets);

    foreach ($legacyAssets as $path) {
        Storage::disk('local')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    }

    expect($settings->brandingUrls())->toBe(['logoUrl' => null, 'logoDarkUrl' => null, 'faviconUrl' => null]);
    expect(array_intersect_key($settings->all(), $legacyAssets))->toEqual($legacyAssets);

    foreach (array_keys(SettingsRepositoryService::BRANDING_ASSETS) as $asset) {
        $this->get(route('branding.show', $asset))->assertNotFound();
    }
});
