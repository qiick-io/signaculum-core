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
