<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SettingsRepositoryService;

beforeEach(function (): void {
    syncPermissions();
    $this->withIdentityConfirmationFixture();
});

it('ignores a text parameter that arrives as an array', function (string $url): void {
    $this->actingAs(User::factory()->instanceAdmin()->create());

    $this->get($url)->assertOk();
})->with([
    '/organisations?search[]=x',
    '/admin/users?search[]=x&sort[]=x&direction[]=x&status[]=x',
    '/admin/groups?search[]=x&sort[]=x&direction[]=x',
    '/admin/groups/member-options?search[]=x',
    '/admin/applications?search[]=x&sort[]=x&direction[]=x',
    '/admin/activity-logs?search[]=x&user_search[]=x&event[]=x&log_name[]=x&date_from[]=x&date_to[]=x',
    '/settings/api-keys?search[]=x&perimeter[]=x',
]);

it('ignores an array search in the lists of one organisation', function (string $route): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner);

    $this->actingAs($owner)->get(route($route, [$organisation, 'search' => ['x']]))->assertOk();
})->with(['organisations.show', 'organisations.invitations.index', 'organisations.member-options']);

it('ignores an array search in the Admin API', function (string $path, ApiKeyScopeEnum $scope): void {
    ['plain' => $plain] = adminApiKey([$scope->value]);

    $this->withToken($plain)->getJson("/api/v1/{$path}?search[]=x")->assertOk();
})->with([
    ['users', ApiKeyScopeEnum::UsersRead],
    ['organisations', ApiKeyScopeEnum::OrganisationsRead],
    ['applications', ApiKeyScopeEnum::ApplicationsRead],
]);

it('refuses an export with a filter that is no text or too long', function (string $filter, mixed $value): void {
    $this->actingAs(User::factory()->instanceAdmin()->create())
        ->get(route('admin.activity-logs.export', [$filter => $value]))
        ->assertSessionHasErrors($filter);
})->with([
    ['search', ['x']],
    ['search', str_repeat('x', 256)],
    ['format', ['json']],
]);

it('answers an array prompt and an array email without a server error', function (): void {
    app(SettingsRepositoryService::class)->save(['email_code_login_enabled' => true]);

    $this->get('/login/email-code?email[]=x')->assertOk();
    expect($this->actingAs(User::factory()->create())->get('/oauth/authorize?client_id=x&prompt[]=login')->getStatusCode())->toBeLessThan(500);
});

it('treats % and _ in a search as text', function (): void {
    $this->actingAs(User::factory()->instanceAdmin()->create(['email' => 'admin@example.test']));
    Organisation::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    Organisation::factory()->create(['name' => '100% Acme!', 'slug' => 'full-acme']);
    User::factory()->create(['email' => 'john.smith@example.test']);
    User::factory()->create(['email' => 'john_smith@example.test']);
    UserGroup::factory()->create(['name' => 'Writers']);

    $this->get(route('organisations.index', ['search' => '_']))->assertInertia(fn ($page) => $page->where('organisations.total', 0));
    $this->get(route('organisations.index', ['search' => '100% acme!']))->assertInertia(fn ($page) => $page->where('organisations.total', 1));
    $this->get(route('admin.users.index', ['search' => 'JOHN_smith']))->assertInertia(fn ($page) => $page->has('users.data', 1));
    $this->getJson(route('admin.groups.index', ['search' => '%']))->assertJsonCount(0, 'data');
});

it('does not show the whole list for a search that is too long', function (): void {
    $this->actingAs(User::factory()->instanceAdmin()->create());
    Organisation::factory()->create();

    $this->get(route('organisations.index', ['search' => str_repeat('x', 300)]))
        ->assertInertia(fn ($page) => $page->where('organisations.total', 0)->where('search', str_repeat('x', 255)));
});
