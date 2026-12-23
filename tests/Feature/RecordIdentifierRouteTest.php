<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('constrains application route parameters used as record IDs', function (): void {
    $identifierPatterns = (new RoutingRoute('GET', '{number}/{uuid}', []))
        ->whereNumber('number')
        ->whereUuid('uuid')
        ->wheres;
    $unconstrained = [];

    foreach (Route::getRoutes() as $route) {
        $controller = ltrim($route->getControllerClass() ?? '', '\\');
        $isPasskeyDeletion = $route->getName() === 'passkey.destroy';
        if ($controller !== '' && $controller !== RedirectController::class
            && ! str_starts_with($controller, 'App\\') && ! $isPasskeyDeletion) {
            continue;
        }

        // The global user binder also runs for endpoints with an untyped user parameter.
        $identifierParameters = ['user'];
        foreach ($route->signatureParameters(['subClass' => Model::class]) as $argument) {
            $parameter = $argument->getName();
            if (! in_array($parameter, $route->parameterNames(), true)) {
                $parameter = Str::snake($parameter);
            }

            $modelClass = Reflector::getParameterClassName($argument);
            if ($modelClass === null) {
                continue;
            }

            $field = $route->bindingFieldFor($parameter) ?? (new $modelClass)->getRouteKeyName();
            if (in_array($field, ['id', 'public_id', 'uuid', 'subject'], true)) {
                $identifierParameters[] = $parameter;
            }
        }

        foreach ($route->parameterNames() as $parameter) {
            if (! in_array($parameter, $identifierParameters, true)
                && preg_match('/^(?:id|uuid)$|(?:_id|_uuid|Id|Uuid)$/', $parameter) !== 1) {
                continue;
            }

            $isSessionIdentifier = $route->named('sessions.destroy') && $parameter === 'publicId';
            $allowedPatterns = $isSessionIdentifier ? ['[0-9a-f]{64}'] : $identifierPatterns;

            if (in_array($route->wheres[$parameter] ?? null, $allowedPatterns, true)) {
                continue;
            }

            $unconstrained[] = sprintf('%s %s [%s]', $route->methods()[0], $route->uri(), $parameter);
        }
    }

    expect($unconstrained)->toBe([]);
});

it('rejects a malformed member ID in the user binder before lookup', function (): void {
    $route = Route::getRoutes()->getByName('organisations.members.update');
    $bindUser = Route::getBindingCallback('user');
    $this->expectsDatabaseQueryCount(0);

    expect(fn () => $bindUser('invalid-id', $route))->toThrow(NotFoundHttpException::class);
});
