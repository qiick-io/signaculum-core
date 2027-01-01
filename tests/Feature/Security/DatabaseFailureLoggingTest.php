<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Jobs\SyncLdapUsersJob;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Exceptions\AuditWriteException;
use Qiick\Audit\Models\Activity;

function personalDataWriteFailure(): QueryException
{
    $driverFailure = new PDOException('Synthetic database failure', 23000);
    $driverFailure->errorInfo = ['23000', 19, 'Synthetic database failure'];

    return new QueryException(
        'testing',
        'update users set email = ?',
        ['private-address@example.test'],
        $driverFailure,
    );
}

it('reports a wrapped database error with only its class and code', function (): void {
    Log::shouldReceive('error')->once()->with('Database operation failed.', [
        'exception_class' => QueryException::class,
        'exception_code' => '23000',
    ]);

    report(new RuntimeException('LDAP update failed', previous: personalDataWriteFailure()));
});

it('logs a failed LDAP write with only its database error class and code', function (): void {
    Log::shouldReceive('warning')->once()->with('LDAP user sync job failed', [
        'exception_class' => QueryException::class,
        'exception_code' => '23000',
    ]);

    (new SyncLdapUsersJob)->failed(personalDataWriteFailure());
});

it('redacts a database failure when the purge result cannot be recorded', function (): void {
    config(['cache.default' => 'database']);
    Activity::creating(fn () => throw personalDataWriteFailure());
    Log::shouldReceive('error')->once()->with('The outcome of the activity log purge could not be recorded.', [
        'exception_class' => AuditWriteException::class,
        'exception_code' => '23000',
    ]);

    app(PurgeActivityLogAction::class)->execute();
});
