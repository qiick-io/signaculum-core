<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('finds a user outside the first options and filters the log by that user', function (): void {
    syncPermissions();
    User::factory()->count(25)->create(['first_name' => 'Aaa']);
    $member = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
    activity()->causedBy($member)->event('updated')->log('Changed by Mia');
    activity()->causedByAnonymous()->event('updated')->log('Changed by nobody');
    $this->actingAs(instanceAdmin());

    $page = visit('/admin/activity-logs')
        ->assertSee('Changed by nobody')
        ->click('button:has-text("Filters")')
        ->click('[role="option"]:has-text("User")')
        ->fill('[role="dialog"] input', 'mia member')
        ->click('[role="option"]:has-text("Mia Member")')
        ->assertSee('Changed by Mia')
        ->assertDontSee('Changed by nobody');

    $page->assertScript('() => new URL(location.href).searchParams.has("user_search")', false)
        ->assertScript("() => new URL(location.href).searchParams.get('user_ids') === '{$member->id}'", true)
        ->assertNoJavaScriptErrors();
});
