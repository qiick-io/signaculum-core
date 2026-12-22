<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Models\UserGroup;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('keeps super-admin exclusive in the group form', function (): void {
    $this->actingAs(instanceAdmin());

    $browserPage = visitA11y(route('admin.groups.index', absolute: false), 'light')->page();
    $browserPage->getByRole('button', ['name' => 'New group'])->first()->click();

    $form = $browserPage->getByRole('dialog');
    $form->waitFor();
    $admin = $form->getByRole('checkbox', ['name' => 'admin', 'exact' => true]);
    $superAdmin = $form->getByRole('checkbox', ['name' => 'super-admin', 'exact' => true]);

    $admin->click();
    $superAdmin->click();

    expect($superAdmin->isChecked())->toBeTrue()
        ->and($admin->isChecked())->toBeFalse()
        ->and($admin->isDisabled())->toBeTrue();

    $superAdmin->click();

    expect($admin->isDisabled())->toBeFalse();
});

it('says why a super-admin role that comes from a group cannot be revoked', function (): void {
    signInForBrowserConfirmation(instanceAdmin());
    $target = User::factory()->create(['first_name' => 'Grouped', 'is_active' => false]);
    $group = UserGroup::factory()->create(['name' => 'Platform owners']);
    accessFixtureWrite($group, fn () => $group->roles()->attach(Role::findByName(RoleEnum::SuperAdmin->value)->id));
    accessFixtureWrite($group, fn () => $group->users()->attach($target->id));

    $page = visitA11y(route('admin.users.index', ['search' => 'Grouped'], absolute: false), 'light');
    $browserPage = $page->page();
    $browserPage->getByRole('button', ['name' => 'More actions'])->first()->click();
    $browserPage->getByRole('menuitem', ['name' => 'Remove instance admin'])->click();
    $browserPage->getByRole('alertdialog')->locator('[data-test="confirm-destructive"]')->click();

    confirmBrowserIdentity($page)
        ->assertSee('This user is a super-admin through a group (Platform owners).');
});
