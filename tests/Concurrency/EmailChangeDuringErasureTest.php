<?php

declare(strict_types=1);

use App\Actions\UpdateOwnProfileAction;
use App\Models\ErasureRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An email change and an erasure of the same account in two sessions: the change is refused as soon
 * as the case is committed, also inside a transaction that started reading before.
 */
beforeEach(function (): void {
    if (! in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Needs a database with row locks and a second session.');
    }

    config(['database.connections.eraser' => config('database.connections.'.DB::getDefaultConnection())]);
    $this->user = User::factory()->create(['email' => 'held@example.test']);
    $this->openCase = fn (): bool => DB::connection('eraser')->table('erasure_requests')->insert([
        'id' => (string) Str::uuid7(), 'mode' => 'anonymise', 'status' => ErasureRequest::STATUS_RUNNING, 'steps' => '{}',
        'user_id' => $this->user->id, 'requested_at' => now(),
    ]);
    $this->changeEmail = fn (): bool => app(UpdateOwnProfileAction::class)->execute($this->user, ['email' => 'moved@example.test'], 'session');
});

afterEach(function (): void {
    if (in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
        DB::purge('eraser');
        $this->truncateDatabaseTables();
    }
});

it('refuses the change when the erasure began after the transaction started reading', function (): void {
    expect(fn () => DB::transaction(function (): void {
        ErasureRequest::query()->count();
        ($this->openCase)();
        ($this->changeEmail)();
    }))->toThrow(ValidationException::class)
        ->and(User::query()->whereKey($this->user->id)->value('email'))->toBe('held@example.test');
});

it('refuses the change without waiting while a step of the erasure runs', function (): void {
    ($this->openCase)();
    DB::connection('eraser')->beginTransaction();
    DB::connection('eraser')->table('erasure_requests')->lockForUpdate()->get();
    $startedAt = microtime(true);

    expect($this->changeEmail)->toThrow(ValidationException::class)
        ->and(microtime(true) - $startedAt)->toBeLessThan(5.0);

    DB::connection('eraser')->rollBack();
});
