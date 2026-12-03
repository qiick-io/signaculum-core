<?php

declare(strict_types=1);

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Access\Testing\AssertsPrincipalsSchema;

/**
 * The `principals` schema is qiick/laravel-access' (design §15), with Signaculum's settings:
 * organisations required, `instance_service` the only instance type, and a restrict foreign key
 * to `organizations` added by Signaculum's own migration. The package's probe proves it on the
 * migrated database (§15.6, P9): one principal per membership, the organisation rule both ways,
 * the instance singleton, a user with principals cannot be deleted, and an organisation with
 * principals cannot be deleted.
 */
test('the principals schema enforces the package rules with organisations required', function (): void {
    $probe = new AssertsPrincipalsSchema(
        DB::connection(),
        fn (): int => User::factory()->create()->id,
        fn (): string => (string) Organization::factory()->create()->getKey(),
        fn (string $organisationId) => DB::table('organizations')->where('id', $organisationId)->delete(),
    );

    $probe->assertShape();
    // The package probe creates the first singleton itself. This product has seeded
    // both singletons already, so exercise those same refusals against the live rows.
    config(['access.principals.instance_types' => []]);
    $probe->assertConstraints();

    foreach (['instance_service', 'ceiling'] as $type) {
        expect(DB::table('principals')->where('type', $type)->whereNull('organisation_id')->count())->toBe(1);

        $row = ['id' => Str::uuid7()->toString(), 'name' => 'Duplicate instance principal', 'type' => $type];
        expect(fn () => DB::transaction(fn () => DB::table('principals')->insert($row)))->toThrow(QueryException::class);

        $withUser = [...$row, 'user_id' => User::factory()->create()->id];
        expect(fn () => DB::transaction(fn () => DB::table('principals')->insert($withUser)))->toThrow(QueryException::class);
    }
});
