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
        private readonly ResourceIndicatorService $resourceIndicators,
    ) {}

    public function verify(string $jwt, bool $isExpiryChecked = true): ?Token
    {
        $token = $this->signedToken($jwt);

        if ($token === null || ! $this->isAccessTokenType($token->headers()->get('typ'))) {
            return null;
        }

        $issuer = (string) config('oidc.provider_issuer');

        if ($issuer === '') {
            throw new LogicException('The OIDC issuer must be configured.');
        }

        $constraints = [new IssuedBy($issuer)];

        if ($isExpiryChecked) {
            $constraints[] = new PermissiveValidAt($this->wallClock());
        }

        $claims = $token->claims();

        if (! (new Validator)->validate($token, ...$constraints) || ! $this->hasRegisteredClaimShapes($jwt)) {
            return null;
        }

        $clientId = $claims->get('client_id');
        $subject = $claims->get('sub');
        $record = $this->record($claims->get('jti'), $clientId);

        if ($record === null || ! is_string($subject) || $subject !== $this->expectedSubject($record)) {
            return null;
        }

        $resource = $record->getAttribute('resource_indicator');
        $audience = is_string($resource) && $resource !== '' ? $resource : OidcAccessToken::defaultAudience();

        if (! (new Validator)->validate($token, new PermittedFor($audience))) {
            return null;
        }

        if ($isExpiryChecked && ($record->expires_at === null || $record->expires_at->isPast()
            || ! $this->resourceIndicators->isAllowedForClient($audience, $record->client_id))) {
            return null;
        }

        return $record;
    }

    /**
     * A Passport access token issued before RFC 9068, exactly as league issued it: header
     * `typ` `JWT`, `aud` the client id as one string, no `iss` and no `client_id`. Such
     * tokens are refused everywhere except revocation, so a client can still revoke the
     * grant of one it holds (RFC 7009 §2.1).
     */
    public function verifyLegacy(string $jwt): ?Token
    {
        $token = $this->signedToken($jwt);
        $header = $this->rawSegment($jwt, 0);
        $payload = $this->rawSegment($jwt, 1);

        if ($token === null || $header === null || $payload === null
            || ($header->typ ?? null) !== 'JWT'
            || property_exists($payload, 'iss') || property_exists($payload, 'client_id')
            || ! is_string($payload->aud ?? null)) {
            return null;
        }

        return $this->record($payload->jti ?? null, $payload->aud);
    }

    /**
     * RFC 7519 §4.1 on the JSON as signed, before the JWT library normalises it (it turns
     * numeric strings into dates and JSON objects into PHP arrays): `aud` is a string or
     * an array of strings, and `exp`, `iat` and an optional `nbf` are NumericDates.
     */
    private function hasRegisteredClaimShapes(string $jwt): bool
    {
        $payload = $this->rawSegment($jwt, 1);
        $audience = $payload->aud ?? null;
        $isNumericDate = fn (mixed $value): bool => is_int($value) || is_float($value);

        return $payload !== null
            && (is_string($audience) || (is_array($audience) && array_filter($audience, fn (mixed $value): bool => ! is_string($value)) === []))
            && $isNumericDate($payload->exp ?? null)
            && $isNumericDate($payload->iat ?? null)
            && (! property_exists($payload, 'nbf') || $isNumericDate($payload->nbf));
    }

    /**
     * One JOSE segment decoded with JSON objects kept as objects (only called on a JWT
     * the library already parsed).
     */
    private function rawSegment(string $jwt, int $index): ?object
    {
        $segment = strtr(explode('.', $jwt)[$index] ?? '', '-_', '+/');
        $decoded = json_decode((string) base64_decode($segment.str_repeat('=', (4 - strlen($segment) % 4) % 4), true));

        return $decoded instanceof \stdClass ? $decoded : null;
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

        $passportToken = Passport::token();
        $resource = $this->resourceIndicators->query(ResourceIndicatorService::ACCESS_TOKENS)
            ->select('resource')->whereColumn('passport_id', $passportToken->qualifyColumn('id'));
        $record = $passportToken->newQuery()->addSelect(['resource_indicator' => $resource])->whereKey($tokenId)->first();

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
