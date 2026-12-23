<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('keeps the first column readable and inside its cell on a phone', function (): void {
    syncPermissions();
    $longName = str_repeat('Longname', 25);
    $admin = instanceAdmin();
    User::factory()->create(['first_name' => $longName, 'last_name' => 'Person']);
    UserGroup::factory()->create(['name' => $longName]);
    createOidcClient();
    $organisation = Organisation::factory()->create(['name' => $longName]);
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $admin->id, 'roles' => [OrganisationRoleEnum::Owner->value]]);
    $this->actingAs($admin);

    foreach (['/admin/users', '/admin/groups', '/admin/applications', '/organisations', "/organisations/{$organisation->id}"] as $path) {
        $page = visit($path)->resize(390, 844)->assertPresent('tbody tr td[data-pinned-edge]');

        // Every primary cell is at least 9rem wide, and its text ends inside it.
        $page->assertScript(<<<'JS'
            () => Array.from(document.querySelectorAll('tbody td[data-pinned="left"][data-pinned-edge]')).every((cell) => {
                const box = cell.getBoundingClientRect();

                return box.width >= 143 && Array.from(cell.querySelectorAll('*')).every((element) => element.getBoundingClientRect().right <= box.right + 1);
            })
            JS, true);
    }
});
