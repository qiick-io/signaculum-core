<?php

declare(strict_types=1);

use App\Actions\RevokeOtherBrowserSessionsAction;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('shows the login page instead of the previous page on Back after a logout', function (): void {
    syncPermissions();
    $user = User::factory()->create(['first_name' => 'Previous', 'last_name' => 'Person', 'password' => 'a password long enough']);

    $page = visit('/login')
        ->fill('email', $user->email)
        ->fill('password', 'a password long enough')
        ->press('[data-test="login-button"]')
        ->assertPathIs('/dashboard');

    // One full page load and one Inertia visit, so both the page cache and the history state are covered.
    $page->navigate('/settings/profile')
        ->assertValue('first_name', 'Previous');
    $page->script("() => document.querySelector('a[href$=\"/dashboard\"]').click()");
    $page->assertPathIs('/dashboard')
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPresent('#email');

    foreach (range(1, 2) as $step) {
        // The login page stays on screen while Inertia asks the server for the page it cannot decrypt.
        $page->back()->assertDontSee('Previous')->wait(1)
            ->assertTitleContains('Log in')
            ->assertPresent('#email')
            ->assertDontSee('Previous');
    }
});

it('rotates history before continuing from OpenID Connect logout', function (): void {
    syncPermissions();
    $user = User::factory()->create(['first_name' => 'Private', 'password' => 'a password long enough']);
    $page = visit('/login')
        ->fill('email', $user->email)
        ->fill('password', 'a password long enough')
        ->press('[data-test="login-button"]')
        ->assertPathIs('/dashboard');
    $page->navigate('/settings/profile')->assertValue('first_name', 'Private');

    $browser = $page->page();
    $previousKey = $browser->evaluate("() => sessionStorage.getItem('historyKey')");
    expect($previousKey)->toBeString();

    // The health route stands in for the RP without loading another Inertia page.
    $continueUrl = $browser->evaluate('() => window.location.origin').'/health/live';
    $client = createOidcClient();
    $client->forceFill(['post_logout_redirect_uris' => [$continueUrl]])->save();
    $page->navigate('/oauth/end-session?'.http_build_query([
        'id_token_hint' => mintSignedHint($user, $client->getKey()),
        'post_logout_redirect_uri' => $continueUrl,
        'state' => 'logout-completed',
    ]));
    $browser->getByText('"status":"ok"')->waitFor();
    expect($browser->url())->toBe($continueUrl.'?state=logout-completed');

    expect($browser->evaluate("() => sessionStorage.getItem('historyKey')"))->not->toBe($previousKey);
    $page->back()->page()->locator('#email')->waitFor();
    $page->assertPathIs('/login')->assertDontSee('Private');
});

it('revalidates private Back navigation after the server ends the session', function (bool $isIdleTimeout): void {
    config(['session.driver' => 'database']);
    syncPermissions();
    $user = User::factory()->create(['first_name' => 'Private', 'password' => 'a password long enough']);
    $page = visit('/login')
        ->fill('email', $user->email)
        ->fill('password', 'a password long enough')
        ->press('[data-test="login-button"]')
        ->assertPathIs('/dashboard');
    $page->navigate('/settings/profile')->assertValue('first_name', 'Private');

    $browser = $page->page();
    $previousKey = $browser->evaluate("() => sessionStorage.getItem('historyKey')");
    expect($previousKey)->toBeString();
    expect($browser->evaluate('() => history.state?.page instanceof ArrayBuffer'))->toBeTrue();
    $page->script("() => document.querySelector('a[href$=\"/dashboard\"]').click()");
    $page->assertPathIs('/dashboard');

    $sessions = DB::table('sessions')->where('user_id', $user->id);
    expect($sessions->exists())->toBeTrue();
    if ($isIdleTimeout) {
        $sessions->update(['last_activity' => now()->subMinutes(config()->integer('session.lifetime') + 1)->timestamp]);
    } else {
        app(RevokeOtherBrowserSessionsAction::class)->execute($user, 'another-browser');
        expect($sessions->exists())->toBeFalse();
    }

    // Drop the resolved guard and session store shared by the test server between requests.
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    $this->app->forgetInstance('session.store');
    $page->back()->page()->locator('[data-test="login-button"]')->waitFor();
    $page->assertPathIs('/login')->assertDontSee('Private');
    expect($browser->evaluate("() => sessionStorage.getItem('historyKey')"))->not->toBe($previousKey);
})->with([
    'idle timeout' => true,
    'remote revocation' => false,
]);
