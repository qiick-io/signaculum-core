<?php

declare(strict_types=1);

use App\Support\InertiaFlashToast;

it('gives each toast flash a unique delivery id (FB1)', function (): void {
    $first = InertiaFlashToast::payload('success', 'Saved');
    $second = InertiaFlashToast::payload('success', 'Saved');

    expect($first['type'])->toBe('success')
        ->and($first['message'])->toBe('Saved')
        ->and($first['id'])->not->toBe('')
        ->and($second['id'])->not->toBe($first['id']);
});

it('uses a ULID delivery id on the toast payload', function (): void {
    $payload = InertiaFlashToast::payload('success', 'Saved');

    expect($payload)->toHaveKeys(['type', 'message', 'id'])
        ->and($payload['id'])->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/i');
});
