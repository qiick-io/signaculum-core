<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\InstanceHealthService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    syncPermissions();
});

it('sends the instance health snapshot only to a super-admin', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();

    $administrator = User::factory()->create();
    accessFixtureWrite($administrator, fn () => $administrator->assignRole(RoleEnum::SuperAdmin->value));

    $this->actingAs($administrator)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('instanceHealth')
            ->has('instanceHealth.queue.failed')
            ->where('instanceHealth.excubiaUrl', null));

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));
});
