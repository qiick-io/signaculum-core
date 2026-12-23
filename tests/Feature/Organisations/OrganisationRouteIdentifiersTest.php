<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('matches only numeric invitation and member identifiers', function (string $method, string $routeName): void {
    $organisation = (string) Str::uuid();
    $routes = Route::getRoutes();

    $valid = Request::create(route($routeName, [$organisation, '123']), $method);
    $invalid = Request::create(route($routeName, [$organisation, 'invalid-id']), $method);

    expect($routes->match($valid)->getName())->toBe($routeName)
        ->and(fn () => $routes->match($invalid))->toThrow(NotFoundHttpException::class);
})->with([
    ['PUT', 'organisations.invitations.update'],
    ['DELETE', 'organisations.invitations.destroy'],
    ['PUT', 'organisations.members.update'],
    ['DELETE', 'organisations.members.destroy'],
]);
