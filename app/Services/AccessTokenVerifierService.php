<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Oidc\OidcAccessToken;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermissiveValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Verifies a presented access token JWT and returns its `oauth_access_tokens` row, for
 * every endpoint that accepts one: userinfo (RFC 9068 §4), introspection (RFC 7662) and
 * revocation (RFC 7009). The database id `jti` is trusted only after the signature.
 *
 * An RFC 9068 token must have:
 * - header `typ` `at+jwt` or `application/at+jwt`, case-insensitive (§2.1, §4);
 * - a valid Passport RS256 signature, `iss` = the issuer, `aud` a list of strings that
 *   contains this resource (§4);
 * - `exp` (required) not passed, `iat` and `nbf` not in the future (§2.2, RFC 7519 §4.1.4);
 * - string `jti`, `client_id` and `sub`; the row of `jti` must belong to `client_id`, and
 *   `sub` must be that row's user subject, or the client id when it has no user (§2.2);
 * - an unexpired row, unless the caller only revokes.
 *
 * Revoked rows are returned: each endpoint decides what a revoked token means.
 */
final class AccessTokenVerifierService
{
    /** @var list<string> */
    private const array ACCESS_TOKEN_TYPES = ['at+jwt', 'application/at+jwt'];

    public function __construct(
        private readonly AccessTokenKeyService $accessTokenKeyService,
    ) {}

    public function verify(string $jwt, bool $isExpiryChecked = true): ?Token
    {
        $token = $this->signedToken($jwt);

        if ($token === null || ! $this->isAccessTokenType($token->headers()->get('typ'))) {
            return null;
        }

        $issuer = (string) config('oidc.issuer');

        if ($issuer === '') {
            throw new LogicException('The OIDC issuer must be configured.');
        }

        $constraints = [new IssuedBy($issuer), new PermittedFor(OidcAccessToken::defaultAudience())];

        if ($isExpiryChecked) {
            $constraints[] = new PermissiveValidAt($this->wallClock());
        }

        $claims = $token->claims();
        $audience = $claims->get('aud');

        if (! (new Validator)->validate($token, ...$constraints)
            || ! $claims->get('exp') instanceof DateTimeImmutable
            || ! $claims->get('iat') instanceof DateTimeImmutable
            || ! is_array($audience) || ! array_is_list($audience)
            || array_filter($audience, fn (mixed $value): bool => ! is_string($value)) !== []) {
            return null;
        }

        $clientId = $claims->get('client_id');
        $subject = $claims->get('sub');
        $record = $this->record($claims->get('jti'), $clientId);

        if ($record === null || ! is_string($subject) || $subject !== $this->expectedSubject($record)) {
            return null;
        }

        if ($isExpiryChecked && ($record->expires_at === null || $record->expires_at->isPast())) {
            return null;
        }

        return $record;
    }

    /**
     * A Passport access token issued before RFC 9068 (header `typ` `JWT`, `aud` = the
     * client id, no `iss` or `client_id`). Such tokens are refused everywhere except
     * revocation, so a client can still revoke the grant of one it holds (RFC 7009 §2.1).
     */
    public function verifyLegacy(string $jwt): ?Token
    {
        $token = $this->signedToken($jwt);

        if ($token === null || $token->headers()->get('typ') !== 'JWT' || $token->claims()->has('client_id')) {
            return null;
        }

        $audience = $token->claims()->get('aud');

        return is_array($audience) && count($audience) === 1
            ? $this->record($token->claims()->get('jti'), $audience[0])
            : null;
    }

    private function signedToken(string $jwt): ?UnencryptedToken
    {
        if ($jwt === '') {
            return null;
        }

        try {
            $token = (new Parser(new JoseEncoder))->parse($jwt);
        } catch (Throwable) {
            return null;
        }

        $publicKey = $this->accessTokenKeyService->publicKey();
        $publicKeyContents = $publicKey->getKeyContents();

        if ($publicKeyContents === '') {
            throw new LogicException('The Passport public key must be configured.');
        }

        $signedWith = new SignedWith(new Sha256, InMemory::plainText($publicKeyContents, $publicKey->getPassPhrase() ?? ''));

        return $token instanceof UnencryptedToken && (new Validator)->validate($token, $signedWith) ? $token : null;
    }

    private function isAccessTokenType(mixed $type): bool
    {
        return is_string($type) && in_array(strtolower($type), self::ACCESS_TOKEN_TYPES, true);
    }

    /**
     * The row named by the signed `jti`, only when it belongs to the signed client.
     */
    private function record(mixed $tokenId, mixed $clientId): ?Token
    {
        if (! is_string($tokenId) || $tokenId === '' || ! is_string($clientId) || ! Str::isUuid($clientId)) {
            return null;
        }

        /** @var Token|null $record */
        $record = Passport::token()->newQuery()->whereKey($tokenId)->first();

        return $record !== null && hash_equals((string) $record->client_id, $clientId) ? $record : null;
    }

    private function expectedSubject(Token $record): ?string
    {
        if ($record->user_id === null) {
            return (string) $record->client_id;
        }

        // Kept on the row so introspection reads the user once.
        $user = User::query()->find($record->user_id, ['id', 'subject', 'email']);
        $record->setRelation('user', $user);

        return $user?->subject;
    }

    private function wallClock(): ClockInterface
    {
        return new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable;
            }
        };
    }
}
