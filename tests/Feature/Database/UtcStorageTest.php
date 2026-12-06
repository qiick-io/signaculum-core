<?php

declare(strict_types=1);

use App\Models\EmailLoginCode;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

test('product datetimes use UTC when the application boots with a local timezone', function () {
    $previousTimezone = date_default_timezone_get();
    config(['app.timezone' => 'Pacific/Auckland']);
    date_default_timezone_set('Pacific/Auckland');

    try {
        app()->getProvider(AppServiceProvider::class)->boot();
        $this->travelTo(Date::parse('2041-01-02T03:04:05+13:00'));

        $code = EmailLoginCode::query()->create([
            'email' => 'utc@example.test',
            'code_hash' => Hash::make('123456'),
            'expires_at' => Date::now()->addMinutes(10),
        ]);

        $row = DB::table('email_login_codes')->where('id', $code->id)->first();
        expect($row->created_at)->toBe('2041-01-01 14:04:05')
            ->and($row->expires_at)->toBe('2041-01-01 14:14:05')
            ->and($code->refresh()->expires_at->getTimezone()->getName())->toBe('UTC');
    } finally {
        date_default_timezone_set($previousTimezone);
    }
});
