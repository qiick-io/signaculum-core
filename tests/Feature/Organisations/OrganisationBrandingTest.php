<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\User;
use App\Services\OrganisationBrandingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Per-organisation branding on login/consent (#67).
 */
function brandingOwner(): User
{
    return User::factory()->create();
}

function brandingOrganisationFor(User $owner): Organisation
{
    $organisation = Organisation::factory()->create();
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $owner->id, 'roles' => ['owner']]);

    return $organisation;
}

test('an organisation owner can save brand colours and logos', function () {
    Storage::fake('local');

    $owner = brandingOwner();
    $organisation = brandingOrganisationFor($owner);

    $this->actingAs($owner)
        ->put(route('organisations.branding.update', $organisation), [
            'brand_color' => '#A24A7B',
            'brand_color_dark' => '#DC77AD',
            'logo' => UploadedFile::fake()->image('logo.png', 120, 40),
        ])
        ->assertRedirect(route('organisations.settings', $organisation));

    $organisation->refresh();

    expect($organisation->brand_color)->toBe('#A24A7B')
        ->and($organisation->brand_color_dark)->toBe('#DC77AD')
        ->and($organisation->logo_path)->not->toBeNull();

    Storage::disk('local')->assertExists($organisation->logo_path);

    $this->get(route('organisations.branding.show', [
        'organisation' => $organisation->id,
        'asset' => 'logo',
    ]))->assertOk();
});

test('a non member cannot update organisation branding', function () {
    $organisation = Organisation::factory()->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->put(route('organisations.branding.update', $organisation), [
            'brand_color' => '#A24A7B',
        ])
        ->assertForbidden();
});

test('login with organisation query uses that org branding and falls back to instance', function () {
    Storage::fake('local');

    $organisation = Organisation::factory()->create([
        'brand_color' => '#112233',
        // #112233 alone is too dark for the dark theme's focus ring; a lighter dark-mode
        // colour keeps the pair within WCAG AA, so the organisation colours apply.
        'brand_color_dark' => '#88AACC',
        'logo_path' => null,
    ]);

    $this->get(route('login', ['organisation' => $organisation->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('auth/login')
            ->where('projectAppearance.organisationSlug', $organisation->slug)
            ->where('projectAppearance.themeCss.brandPrimary', '#112233'));

    expect(session(OrganisationBrandingService::SESSION_ID_KEY))->toBe($organisation->id);

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('projectAppearance.organisationSlug', $organisation->slug));
});

test('a slug in login_hint does not select an organisation', function () {
    $organisation = Organisation::factory()->create(['brand_color' => '#445566']);

    $this->get(route('login', ['login_hint' => $organisation->slug]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('projectAppearance.organisationSlug', null));

    $this->get(route('login', ['organisation' => $organisation->slug]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('projectAppearance.organisationSlug', null));
});

test('an email login_hint does not capture organisation branding', function () {
    Organisation::factory()->create(['slug' => 'acme']);

    $this->get(route('login', ['login_hint' => 'user@example.com']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('projectAppearance.organisationSlug', null));
});

test('unknown organisation slug leaves instance branding', function () {
    $this->get(route('login', ['organisation' => 'missing-org']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('projectAppearance.organisationSlug', null));
});

test('the sign-in page renders the organisation brand colour in its theme css', function () {
    $organisation = Organisation::factory()->create(['brand_color' => '#C2410C']);

    // The first paint comes from app.blade.php, so the colour must be in the HTML itself.
    $this->get(route('login', ['organisation' => $organisation->id]))
        ->assertOk()
        ->assertSee('--brand-primary: #C2410C;', false);
});

test('an organisation colour that fails WCAG AA keeps the instance theme', function () {
    // #777777 reaches 4.48:1 with white and about 4:1 with ink, below 4.5:1 for button text.
    $organisation = Organisation::factory()->create(['brand_color' => '#777777']);

    $this->get(route('login', ['organisation' => $organisation->id]))
        ->assertOk()
        ->assertDontSee('--brand-primary: #777777;', false)
        ->assertInertia(fn ($page) => $page
            ->where('projectAppearance.organisationSlug', $organisation->slug)
            ->where('projectAppearance.themeCss.brandPrimary', null));
});

test('signed-in pages keep the instance theme while the organisation stays in the session', function () {
    $organisation = Organisation::factory()->create(['brand_color' => '#C2410C']);
    $user = User::factory()->create();

    $this->withSession([OrganisationBrandingService::SESSION_ID_KEY => $organisation->id])
        ->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('--brand-primary: #C2410C;', false)
        ->assertInertia(fn ($page) => $page
            ->where('projectAppearance.themeCss.brandPrimary', null));
});

test('organisation branding rejects an SVG claiming to be a PNG', function () {
    Storage::fake('local');
    $owner = brandingOwner();
    $organisation = brandingOrganisationFor($owner);
    $fixture = UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"/>');
    $upload = new UploadedFile($fixture->getPathname(), 'logo.png', 'image/png', null, true);

    $this->actingAs($owner)
        ->put(route('organisations.branding.update', $organisation), ['logo' => $upload, 'logo_dark' => $upload])
        ->assertSessionHasErrors(['logo', 'logo_dark']);

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('legacy organisation SVG logos fall back to instance branding', function () {
    Storage::fake('local');
    $path = 'branding/organisations/legacy.svg';
    Storage::disk('local')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    $organisation = Organisation::factory()->create(['logo_path' => $path, 'logo_dark_path' => $path]);

    expect(app(OrganisationBrandingService::class)->brandingUrls($organisation))
        ->toBe(['logoUrl' => null, 'logoDarkUrl' => null]);

    $this->get(route('login', ['organisation' => $organisation->id]))
        ->assertInertia(fn ($page) => $page->where('projectAppearance.logoUrl', null)->where('projectAppearance.logoDarkUrl', null));

    $this->get(route('organisations.branding.show', ['organisation' => $organisation->id, 'asset' => 'logo']))
        ->assertNotFound();
    Storage::disk('local')->assertExists($path);
});
