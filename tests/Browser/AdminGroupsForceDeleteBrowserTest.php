<?php

declare(strict_types=1);

use App\Models\UserGroup;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * M1 / M2: permanent group delete requires typing the exact name; mismatch stays disabled.
 */
it('requires the group name before permanent delete confirm is enabled', function (string $mode): void {
    $admin = instanceAdmin();
    $this->actingAs($admin);

    $group = UserGroup::factory()->create(['name' => 'Typed Force Delete']);
    accessFixtureWrite($group, $group->delete(...));

    $page = visitA11y(route('admin.groups.index', ['trashed' => 1], absolute: false), $mode);
    $browserPage = $page->page();

    $browserPage->getByRole('button', ['name' => 'More actions'])->first()->click();
    $browserPage->getByRole('menuitem', ['name' => 'Delete permanently'])->click();

    $dialog = $browserPage->getByRole('alertdialog');
    $dialog->waitFor();
    $confirm = $dialog->locator('[data-test="confirm-destructive"]');
    expect($confirm->isDisabled())->toBeTrue();

    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('typed force delete');
    expect($confirm->isDisabled())->toBeTrue();

    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('Typed Force Delete');
    expect($confirm->isDisabled())->toBeFalse();

    $dialog->getByRole('button', ['name' => 'Cancel'])->click();
    expect(UserGroup::query()->onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
})->with(['light', 'dark']);

/**
 * Bulk permanent delete: select a row, type the count phrase, wrong phrase stays disabled.
 */
it('requires the bulk phrase after selecting trashed groups', function (string $mode): void {
    $admin = instanceAdmin();
    $this->actingAs($admin);

    $first = UserGroup::factory()->create(['name' => 'Bulk Alpha']);
    $second = UserGroup::factory()->create(['name' => 'Bulk Beta']);
    accessFixtureWrite($first, $first->delete(...));
    accessFixtureWrite($second, $second->delete(...));

    $page = visitA11y(route('admin.groups.index', ['trashed' => 1], absolute: false), $mode);
    $browserPage = $page->page();

    $browserPage->getByRole('checkbox', ['name' => 'Select Bulk Alpha'])->click();
    $browserPage->getByRole('button', ['name' => 'Delete permanently'])->click();

    $dialog = $browserPage->getByRole('alertdialog');
    $dialog->waitFor();
    $confirm = $dialog->locator('[data-test="confirm-destructive"]');
    expect($confirm->isDisabled())->toBeTrue();

    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('delete 2 permanently');
    expect($confirm->isDisabled())->toBeTrue();

    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('delete 1 permanently');
    expect($confirm->isDisabled())->toBeFalse();

    $dialog->getByRole('button', ['name' => 'Cancel'])->click();
    expect(UserGroup::query()->onlyTrashed()->whereKey($first->id)->exists())->toBeTrue();
})->with(['light']);

/**
 * Escape while the write is in flight does not dismiss; a missing trashed target
 * keeps the failure inside the dialog so Cancel and reopen still work.
 */
it('keeps force-delete failures inside the dialog and blocks Escape while confirming', function (): void {
    $admin = instanceAdmin();
    $this->actingAs($admin);

    $slow = UserGroup::factory()->create(['name' => 'Slow Force Delete']);
    accessFixtureWrite($slow, $slow->delete(...));

    $page = visitA11y(route('admin.groups.index', ['trashed' => 1], absolute: false), 'light');
    $browserPage = $page->page();

    $browserPage->getByRole('button', ['name' => 'More actions'])->first()->click();
    $browserPage->getByRole('menuitem', ['name' => 'Delete permanently'])->click();

    $dialog = $browserPage->getByRole('alertdialog');
    $dialog->waitFor();
    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('Slow Force Delete');

    UserGroup::forceDeleting(function (): void {
        usleep(1_500_000);
    });

    $dialog->locator('[data-test="confirm-destructive"]')->click();
    $dialog->press('Escape');
    expect($dialog->isVisible())->toBeTrue();
    $dialog->waitFor(['state' => 'hidden', 'timeout' => 10_000]);

    $failed = UserGroup::factory()->create(['name' => 'Retry Force Delete']);
    accessFixtureWrite($failed, $failed->delete(...));
    $browserPage->reload();

    $browserPage->getByRole('button', ['name' => 'More actions'])->first()->click();
    $browserPage->getByRole('menuitem', ['name' => 'Delete permanently'])->click();
    $dialog = $browserPage->getByRole('alertdialog');
    $dialog->waitFor();
    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('Retry Force Delete');

    // Rename so the typed confirmation no longer matches (422 stays in-dialog via onError).
    accessFixtureWrite($failed, function () use ($failed): void {
        $failed->name = 'Renamed Force Delete';
        $failed->save();
    });

    $dialog->locator('[data-test="confirm-destructive"]')->click();
    $dialog->locator('[data-test="confirm-destructive-error"]')->waitFor(['timeout' => 10_000]);
    expect($dialog->isVisible())->toBeTrue();

    $dialog->getByRole('button', ['name' => 'Cancel'])->click();
    $dialog->waitFor(['state' => 'hidden', 'timeout' => 5_000]);
    expect($dialog->isVisible())->toBeFalse();

    $reopen = UserGroup::factory()->create(['name' => 'Reopen Force Delete']);
    accessFixtureWrite($reopen, $reopen->delete(...));
    $browserPage->reload();
    $browserPage->getByRole('button', ['name' => 'More actions'])->first()->click();
    $browserPage->getByRole('menuitem', ['name' => 'Delete permanently'])->click();
    $dialog = $browserPage->getByRole('alertdialog');
    $dialog->waitFor();
    $confirm = $dialog->locator('[data-test="confirm-destructive"]');
    expect($confirm->isDisabled())->toBeTrue();
    $dialog->locator('[data-test="confirm-destructive-typed"]')->fill('Reopen Force Delete');
    expect($confirm->isDisabled())->toBeFalse();
    $dialog->getByRole('button', ['name' => 'Cancel'])->click();
});
