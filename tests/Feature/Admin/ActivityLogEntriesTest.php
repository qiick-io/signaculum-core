<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Facades\File;
use Qiick\Audit\Models\Activity;

beforeEach(function (): void {
    syncPermissions();
    $this->withIdentityConfirmationFixture();
});

it('writes one entry per sign-in and names no account for a failed one', function (): void {
    $user = User::factory()->create(['password' => 'a password long enough']);
    Activity::query()->delete();
    $this->travel(2)->seconds();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong']);
    expect(Activity::query()->pluck('event')->all())->toBe(['failed'])
        ->and(Activity::query()->sole()->subject_id)->toBeNull();

    $this->travel(2)->seconds();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'a password long enough']);
    expect(Activity::query()->orderBy('id')->pluck('event')->all())->toBe(['failed', 'login']);
});

it('records an unlock by an admin once', function (): void {
    $locked = User::factory()->create(['failed_login_attempts' => 5, 'locked_until' => now()->addHour()]);
    $admin = instanceAdmin();
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

    foreach (range(1, 2) as $attempt) {
        $this->delete(route('admin.users.lockout.destroy', $locked))->assertSessionHasNoErrors();
    }

    $entry = Activity::query()->where('event', ActivityEventEnum::Unlocked->value)->sole();
    expect($entry->subject->is($locked))->toBeTrue()
        ->and($entry->causer->is($admin))->toBeTrue();
});

it('describes a model change with the kind of record', function (): void {
    UserGroup::factory()->create()->update(['name' => 'Renamed']);

    expect(Activity::query()->where('event', 'updated')->latest('id')->firstOrFail()->description)->toBe('User group updated');
});

it('has an event name for every access operation of the package', function (): void {
    $operations = [];

    foreach (File::allFiles(base_path('vendor/qiick/laravel-access/src')) as $sourceFile) {
        preg_match_all("/(?:->record\(\\$?[\w>()-]+, |->change\(\\\$group, )'([a-z-]+)'/", $sourceFile->getContents(), $matches);
        $operations = [...$operations, ...$matches[1]];
    }

    expect($operations)->toContain('create', 'principal-activation', 'group-membership')
        ->and(array_diff($operations, ActivityEventEnum::values()))->toBe([]);
});

it('exports public ids and the changed values', function (string $format): void {
    $admin = User::factory()->instanceAdmin()->create();
    $group = UserGroup::factory()->create(['name' => 'Before']);
    $this->actingAs($admin);
    $group->update(['name' => 'After']);

    $body = $this->get(route('admin.activity-logs.export', ['format' => $format, 'event' => 'updated']))->assertOk()->streamedContent();

    if ($format === 'json') {
        $row = json_decode($body, true)[0];
    } else {
        $lines = array_map(static fn (string $line): array => str_getcsv($line, escape: '\\'), explode("\n", trim(substr($body, 3))));
        $row = array_combine($lines[0], $lines[1]);
    }

    expect($row['causer_id'])->toBe($admin->subject)
        ->and($row['subject_id'])->toBe($group->public_id)
        ->and(json_decode($row['changes'], true)['attributes']['name'])->toBe('After')
        ->and(json_decode($row['changes'], true)['old']['name'])->toBe('Before');
})->with(['json', 'csv']);

it('refuses an export with a filter it cannot apply', function (string $filter): void {
    $this->actingAs(User::factory()->instanceAdmin()->create())->getJson(route('admin.activity-logs.export', [$filter => 'garbage']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($filter);
})->with(['date_from', 'date_to', 'event', 'log_name']);
