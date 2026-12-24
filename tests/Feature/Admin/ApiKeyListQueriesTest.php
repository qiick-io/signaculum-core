<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('checks the issuer of the listed API keys once', function (): void {
    $admin = instanceAdmin();
    $countQueries = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('settings.api-keys.index'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $addKeys = function (int $count) use ($admin): void {
        foreach (range(1, $count) as $number) {
            adminApiKey()['apiKey']->forceFill(['created_by' => $admin->id, 'owner_id' => $admin->id])->save();
        }
    };

    $addKeys(2);
    $countQueries();
    $queriesForTwoKeys = $countQueries();
    $addKeys(8);

    // Each key still reads its own ceiling live, with a transaction check that takes more queries
    // on MySQL. The issuer's roles and groups, about 30 queries, are read once.
    expect($countQueries() - $queriesForTwoKeys)->toBeLessThanOrEqual(8 * 8);
});
