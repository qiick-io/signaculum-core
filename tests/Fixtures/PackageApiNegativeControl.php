<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\App;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Oidc\Services\SsoLoginAuthorizationService as OidcAuthorization;
use Qiick\Oidc\Services\StepUpAuthenticationService;

// Parsed without executing the intentionally prohibited calls.
return static function (?OidcAuthorization $authorization, Authenticatable $user): void {
    $authorization?->pullSecondFactor('web', $user);
    app(OidcAuthorization::class)->recordCallbackLogin('web', $user);
    EffectivePermissionResolver::flushIfResolved();
    $authorization?->recordSecondFactor('web', $user);
    new StepUpAuthenticationService;

    App::make(OidcAuthorization::class)->pullCallbackLogin('web', $user);
    App::make(OidcAuthorization::class)->recordSecondFactor('web', $user);
    $resolver = App::get(EffectivePermissionResolver::class);
    $resolver->isAccountActive($user);
    App::makeWith(parameters: [], abstract: EffectivePermissionResolver::class)->hasEffectiveSuperAdminAssignment($user);
    App::build(EffectivePermissionResolver::class)->cachedVerdictCount($user);
};
