<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\InstanceHealthService;
use Illuminate\Support\Facades\Cache;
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
            ->where('instanceHealth.scheduler.isReadable', true)
            ->where('instanceHealth.excubiaUrl', null));

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));
});

it('marks a missing scheduler heartbeat as never ran, not unreadable', function (): void {
    Cache::forget(InstanceHealthService::SCHEDULER_CACHE_KEY);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $administrator = User::factory()->create();
    accessFixtureWrite($administrator, fn () => $administrator->assignRole(RoleEnum::SuperAdmin->value));

    $this->actingAs($administrator)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instanceHealth.scheduler.lastRunAt', null)
            ->where('instanceHealth.scheduler.isReadable', true));
});
