<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Services;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Sopheak\JwtAuth\Support\OAuthResource;
use Sopheak\JwtAuth\Models\OAuthDeviceCode;
use Sopheak\JwtAuth\Exceptions\OAuthSlowDownException;
use Sopheak\JwtAuth\Exceptions\OAuthExpiredTokenException;
use Sopheak\JwtAuth\Exceptions\OAuthAuthorizationPendingException;
use Sopheak\JwtAuth\Exceptions\OAuthAccessDeniedException;
use Sopheak\JwtAuth\Events\OAuthDeviceCodeDenied;
use Sopheak\JwtAuth\Events\OAuthDeviceCodeApproved;
use Sopheak\JwtAuth\DTO\OAuthDeviceCodeRequest;
use Sopheak\JwtAuth\DTO\OAuthDeviceAuthorization;
use Illuminate\Support\Facades\RateLimiter;
use Sopheak\JwtAuth\DTO\OAuthAuthorizationCode as OAuthAuthorizationCodeDto;
use Sopheak\JwtAuth\DTO\OAuthAuthorizationRequest;
use Sopheak\JwtAuth\DTO\OAuthConsentContext;
use Sopheak\JwtAuth\DTO\OAuthIntrospectionPayload;
use Sopheak\JwtAuth\DTO\OAuthPrincipal;
use Sopheak\JwtAuth\DTO\OAuthTokenResponse;
use Sopheak\JwtAuth\Events\OAuthAuthorizationApproved;
use Sopheak\JwtAuth\Events\OAuthAuthorizationDenied;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidClientException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidGrantException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidScopeException;
use Sopheak\JwtAuth\Exceptions\OAuthMalformedTokenException;
use Sopheak\JwtAuth\Exceptions\OAuthUnsupportedGrantTypeException;
use Sopheak\JwtAuth\Events\OAuthTokenExchanged;
use Sopheak\JwtAuth\Events\OAuthTokenIssued;
use Sopheak\JwtAuth\Events\OAuthTokenRevoked;
use Sopheak\JwtAuth\Models\OAuthAccessToken;
use Sopheak\JwtAuth\Models\OAuthAuthorizationCode;
use Sopheak\JwtAuth\Models\OAuthClient;
use Sopheak\JwtAuth\Models\OAuthRefreshToken;
use Sopheak\JwtAuth\Security\SecretHasher;
use Sopheak\JwtAuth\Support\LastUsedThrottle;

final readonly class OAuthServerService
{
    private const string TOKEN_EXCHANGE_GRANT = 'urn:ietf:params:oauth:grant-type:token-exchange';

    private const string ACCESS_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:access_token';

    private const string DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

    /** Consonants only, no vowels (no accidental words) and no look-alikes. */
    private const string USER_CODE_ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    public function __construct(
        private OAuthClientRepository $clients,
        private OAuthConsentRepository $consents,
        private OAuthScopeRepository $scopes,
        private SecretHasher $hasher,
    ) {
    }

    public function validateAuthorizationRequest(Request $request): OAuthAuthorizationRequest
    {
        if ($request->query('response_type') !== 'code') {
            throw new InvalidArgumentException('Only authorization-code response type is supported.');
        }

        $client = $this->clients->findActiveClient((string) $request->query('client_id'));

        if (! $client instanceof OAuthClient || ! $client->allowsGrant('authorization_code')) {
            throw new AuthenticationException('OAuth client is invalid.');
        }

        $redirectUri = (string) $request->query('redirect_uri');

        if (! $client->allowsRedirectUri($redirectUri)) {
            throw new InvalidArgumentException('OAuth redirect URI is invalid.');
        }

        $codeChallenge = $request->query('code_challenge');
        $codeChallengeMethod = $request->query('code_challenge_method', $codeChallenge !== null ? 'plain' : null);

        $strict = $this->pkceStrict();

        if ($strict && ! is_string($codeChallenge)) {
            throw new InvalidArgumentException('OAuth clients must use PKCE.');
        }

        if (! $client->confidential && (bool) config('sp-jwt.oauth_server.require_pkce_for_public_clients', true) && ! is_string($codeChallenge)) {
            throw new InvalidArgumentException('Public OAuth clients must use PKCE.');
        }

        if ($codeChallengeMethod !== null && ! in_array($codeChallengeMethod, $strict ? ['S256'] : ['plain', 'S256'], true)) {
            throw new InvalidArgumentException('OAuth PKCE code challenge method is invalid.');
        }

        return new OAuthAuthorizationRequest(
            client: $client,
            redirectUri: $redirectUri,
            scopes: $this->scopes->validateForClient($client, $this->scopes->parse($request->query('scope'))),
            state: is_string($request->query('state')) ? $request->query('state') : null,
            codeChallenge: is_string($codeChallenge) ? $codeChallenge : null,
            codeChallengeMethod: is_string($codeChallengeMethod) ? $codeChallengeMethod : null,
            resource: OAuthResource::resolve($request->query('resource')),
        );
    }

    public function approveAuthorizationRequest(
        OAuthAuthorizationRequest $request,
        Authenticatable $user,
        OAuthConsentContext $context,
    ): OAuthAuthorizationCodeDto {
        $scopes = $this->scopes->validateForClient($request->client, $context->scopes ?: $request->scopes);
        $code = bin2hex(random_bytes(32));
        $hash = $this->hasher->hash($code);
        $expiresAt = now()->addMinutes((int) config('sp-jwt.oauth_server.auth_code_ttl_minutes', 10));

        $record = OAuthAuthorizationCode::query()->create([
            'id' => (string) Str::uuid(),
            'client_id' => $request->client->id,
            'user_type' => $user::class,
            'user_id' => (string) $user->getAuthIdentifier(),
            'code_hash' => $hash['hash'],
            'hash_key_id' => $hash['hash_key_id'],
            'redirect_uri' => $request->redirectUri,
            'scopes' => $scopes,
            'claims' => $context->claims,
            'code_challenge' => $request->codeChallenge,
            'code_challenge_method' => $request->codeChallengeMethod,
            'expires_at' => $expiresAt,
            ...$this->resourceColumn($request->resource),
        ]);

        if ($context->remember) {
            $this->consents->rememberConsent($user, $request->client, $scopes);
        }

        Event::dispatch(new OAuthAuthorizationApproved($request, $user, $record));

        return new OAuthAuthorizationCodeDto($code, $request->redirectUri, $expiresAt, $record);
    }

    /**
     * Record that the user denied (or the host rejected) an authorization
     * request and build the RFC 6749 §4.1.2.1 `access_denied` redirect URL.
     */
    public function denyAuthorizationRequest(OAuthAuthorizationRequest $request, ?Authenticatable $user = null): string
    {
        Event::dispatch(new OAuthAuthorizationDenied($request, $user));

        $query = array_filter([
            'error' => 'access_denied',
            'error_description' => 'The resource owner denied the request.',
            'state' => $request->state,
        ], static fn (?string $value): bool => $value !== null);

        return $request->redirectUri . (str_contains($request->redirectUri, '?') ? '&' : '?') . http_build_query($query);
    }

    public function issueTokenFromRequest(Request $request): OAuthTokenResponse
    {
        return match ((string) $request->request->get('grant_type')) {
            'authorization_code' => $this->issueAuthorizationCodeToken($request),
            'client_credentials' => $this->issueClientCredentialsToken($request),
            'refresh_token' => $this->issueRefreshToken($request),
            self::TOKEN_EXCHANGE_GRANT => $this->issueExchangedToken($request),
            self::DEVICE_GRANT => $this->issueDeviceCodeToken($request),
            default => throw new OAuthUnsupportedGrantTypeException('OAuth grant type is unsupported.'),
        };
    }

    /**
     * Authenticate the calling client (HTTP Basic or request body) without
     * checking a grant type. Used by the revoke and introspect endpoints.
     */
    public function authenticateClient(Request $request): OAuthClient
    {
        [$clientId, $clientSecret] = $this->clientCredentials($request);
        $client = $this->clients->findActiveClient($clientId);

        if (! $client instanceof OAuthClient || ! $this->clients->validateSecret($client, $clientSecret)) {
            throw new OAuthInvalidClientException('OAuth client is invalid.');
        }

        return $client;
    }

    /**
     * When $client is given only that client's tokens are affected; tokens of
     * other clients are left alone (RFC 7009 §2.1).
     */
    public function revokeToken(string $token, ?string $hint = null, ?OAuthClient $client = null): void
    {
        $publicId = $this->publicId($token);
        $scoped = static fn ($query) => $client instanceof OAuthClient ? $query->where('client_id', $client->id) : $query;

        if ($hint === 'refresh_token') {
            $scoped(OAuthRefreshToken::query()->where('public_id', $publicId))->update(['revoked_at' => now()]);
        } else {
            $scoped(OAuthAccessToken::query()->where('public_id', $publicId))->update(['revoked_at' => now()]);
            $scoped(OAuthRefreshToken::query()->where('public_id', $publicId))->update(['revoked_at' => now()]);
        }

        Event::dispatch(new OAuthTokenRevoked($token));
    }

    /**
     * A malformed, unknown or (when $client is given) foreign token is reported
     * as inactive rather than raising (RFC 7662 §2.2).
     */
    public function introspect(string $token, ?OAuthClient $client = null): OAuthIntrospectionPayload
    {
        try {
            $principal = $this->validateResourceToken($token);

            if ($client instanceof OAuthClient && $principal->clientId !== $client->id) {
                return new OAuthIntrospectionPayload(active: false);
            }

            return new OAuthIntrospectionPayload(
                active: true,
                clientId: $principal->clientId,
                userType: $principal->userType,
                userId: $principal->userId,
                grantType: $principal->grantType,
                scopes: $principal->scopes,
                claims: $principal->claims,
                tokenId: $principal->tokenId,
                expiresAt: $principal->expiresAt,
            );
        } catch (AuthenticationException|OAuthMalformedTokenException) {
            return new OAuthIntrospectionPayload(active: false);
        }
    }

    public function validateResourceToken(string $token): OAuthPrincipal
    {
        [$publicId, $secret] = $this->parseToken($token);
        $row = OAuthAccessToken::query()->where('public_id', $publicId)->first();

        if (! $row instanceof OAuthAccessToken
            || $row->revoked_at !== null
            || $row->expires_at->isPast()
            || ! $this->hasher->verify($secret, $row->secret_hash, $row->hash_key_id)
        ) {
            throw new AuthenticationException('OAuth token is invalid.');
        }

        $client = $this->clients->findActiveClient($row->client_id);

        if (! $client instanceof OAuthClient) {
            throw new AuthenticationException('OAuth token is invalid.');
        }

        if (LastUsedThrottle::due($row->last_used_at)) {
            $row->forceFill(['last_used_at' => now()])->save();
        }

        return new OAuthPrincipal(
            clientId: $row->client_id,
            userType: $row->user_type,
            userId: $row->user_id === null ? null : (string) $row->user_id,
            grantType: $row->grant_type,
            scopes: $row->scopes ?? [],
            claims: $row->claims ?? [],
            tokenId: $row->id,
            expiresAt: $row->expires_at,
            resource: $row->resource,
        );
    }

    private function issueAuthorizationCodeToken(Request $request): OAuthTokenResponse
    {
        return DB::transaction(function () use ($request): OAuthTokenResponse {
            $client = $this->authenticatedClient($request, 'authorization_code');
            $code = (string) $request->request->get('code');
            $redirectUri = (string) $request->request->get('redirect_uri');

            foreach (OAuthAuthorizationCode::query()->where('client_id', $client->id)->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->get() as $row) {
                if (! $row instanceof OAuthAuthorizationCode) {
                    continue;
                }

                if (! $this->hasher->verify($code, $row->code_hash, $row->hash_key_id)) {
                    continue;
                }

                if ($row->expires_at->isPast() || $row->redirect_uri !== $redirectUri || ! $this->validPkce($row, (string) $request->request->get('code_verifier'))) {
                    throw new OAuthInvalidGrantException('OAuth authorization code is invalid.');
                }

                $resource = OAuthResource::inherit($row->resource, $request->request->get('resource'));
                $row->forceFill(['revoked_at' => now()])->save();

                return $this->issueTokenPair($client, 'authorization_code', $row->scopes ?? [], $row->claims ?? [], $row->user_type, $row->user_id === null ? null : (string) $row->user_id, $resource);
            }

            throw new OAuthInvalidGrantException('OAuth authorization code is invalid.');
        });
    }

    private function issueClientCredentialsToken(Request $request): OAuthTokenResponse
    {
        $client = $this->authenticatedClient($request, 'client_credentials');
        $scopes = $this->scopes->validateForClient($client, $this->scopes->parse($request->request->get('scope')));

        return $this->issueAccessToken($client, 'client_credentials', $scopes, $this->ownerClaims($client), resource: OAuthResource::resolve($request->request->get('resource')));
    }

    /**
     * The client's owner as token claims (`owner_type`, `owner_id`), so a resource
     * server can tell which company or tenant a machine client acts for without a
     * scope convention. Empty when the client has no owner or the option is off.
     *
     * @return array<string, string>
     */
    private function ownerClaims(OAuthClient $client): array
    {
        if (! (bool) config('sp-jwt.oauth_server.owner_claims', false)) {
            return [];
        }

        if (! is_string($client->owner_type) || $client->owner_type === '' || $client->owner_id === null || (string) $client->owner_id === '') {
            return [];
        }

        return ['owner_type' => $client->owner_type, 'owner_id' => (string) $client->owner_id];
    }

    /**
     * RFC 8693 token exchange: trade an access token this client may exchange for a narrower one.
     *
     * The scope can only shrink (a subset of the subject's and of this client's), the lifetime can only
     * shorten (never past the subject's), the user stays the same, `act` records who acted, and the chain
     * has a depth limit. No refresh token is issued.
     */
    private function issueExchangedToken(Request $request): OAuthTokenResponse
    {
        if (! (bool) config('sp-jwt.oauth_server.token_exchange.enabled', false)) {
            throw new OAuthUnsupportedGrantTypeException('OAuth grant type is unsupported.');
        }

        $client = $this->authenticatedClient($request, self::TOKEN_EXCHANGE_GRANT);

        $subjectToken = $request->request->get('subject_token');

        if (! is_string($subjectToken) || $subjectToken === '') {
            throw new InvalidArgumentException('subject_token is required.');
        }

        if ($request->request->get('subject_token_type') !== self::ACCESS_TOKEN_TYPE) {
            throw new InvalidArgumentException('subject_token_type must be ' . self::ACCESS_TOKEN_TYPE . '.');
        }

        try {
            $subject = $this->validateResourceToken($subjectToken);
        } catch (AuthenticationException|OAuthMalformedTokenException) {
            throw new OAuthInvalidGrantException('The subject token is invalid.');
        }

        // The same answer for "not yours to exchange" and "not valid": nothing to learn about other clients' tokens.
        if (! $client->allowsExchangeFrom($subject->clientId)) {
            throw new OAuthInvalidGrantException('The subject token is invalid.');
        }

        $depth = (int) ($subject->claims['exchange_depth'] ?? 0) + 1;

        if ($depth > max(1, (int) config('sp-jwt.oauth_server.token_exchange.max_depth', 2))) {
            throw new OAuthInvalidGrantException('The subject token has been exchanged too many times.');
        }

        $requested = $this->scopes->parse($request->request->get('scope'));

        if ($requested === []) {
            // Nothing asked for: what both the subject and this client allow.
            $scopes = array_values(array_filter($subject->scopes, $client->allowsScope(...)));
        } else {
            $scopes = $this->scopes->validateForClient($client, $requested);

            if (array_diff($scopes, $subject->scopes) !== []) {
                throw new OAuthInvalidScopeException('OAuth scope is not allowed for this subject token.');
            }
        }

        $claims = $subject->claims;
        $actor = ['client_id' => $client->id];

        if (isset($claims['act']) && is_array($claims['act'])) {
            $actor['act'] = $claims['act'];
        }

        $claims['act'] = $actor;
        $claims['exchanged_from'] = $subject->tokenId;
        $claims['exchange_depth'] = $depth;

        $access = $this->createAccessToken($client, self::TOKEN_EXCHANGE_GRANT, $scopes, $claims, $subject->userType, $subject->userId, $subject->expiresAt, OAuthResource::inherit($subject->resource, $request->request->get('resource')));

        Event::dispatch(new OAuthTokenExchanged($access['record'], $subject->tokenId, $client->id));

        return new OAuthTokenResponse(
            accessToken: $access['plaintext'],
            tokenType: 'Bearer',
            expiresIn: max(0, (int) now()->diffInSeconds($access['record']->expires_at, false)),
            scopes: $scopes,
        );
    }

    /**
     * RFC 8628 §3.1: a device asks for a device code and a user code. Show `userCode` and the
     * verification URI to the user; the device keeps `deviceCode` and polls the token endpoint.
     */
    public function requestDeviceAuthorization(Request $request): OAuthDeviceAuthorization
    {
        $this->assertDeviceEnabled();

        $client = $this->authenticatedClient($request, self::DEVICE_GRANT);
        $scopes = $this->scopes->validateForClient($client, $this->scopes->parse($request->request->get('scope')));

        [$publicId, $secret, $deviceCode] = $this->makeOpaqueToken('spdc');
        $secretHash = $this->hasher->hash($secret);
        $userCode = $this->generateUserCode();
        $ttl = max(1, (int) config('sp-jwt.oauth_server.device.ttl_minutes', 15));
        $interval = max(1, (int) config('sp-jwt.oauth_server.device.interval_seconds', 5));

        OAuthDeviceCode::query()->create([
            'id' => (string) Str::uuid(),
            'client_id' => $client->id,
            'device_public_id' => $publicId,
            'device_secret_hash' => $secretHash['hash'],
            'user_code_hash' => $this->hasher->hash($userCode)['hash'],
            'hash_key_id' => $secretHash['hash_key_id'],
            'scopes' => array_values($scopes),
            'status' => 'pending',
            'interval_seconds' => $interval,
            'expires_at' => now()->addMinutes($ttl),
        ]);

        $formatted = substr($userCode, 0, 4) . '-' . substr($userCode, 4);
        $uri = (string) (config('sp-jwt.oauth_server.device.verification_uri') ?: url('/device'));

        return new OAuthDeviceAuthorization(
            deviceCode: $deviceCode,
            userCode: $formatted,
            verificationUri: $uri,
            verificationUriComplete: $uri . (str_contains($uri, '?') ? '&' : '?') . 'user_code=' . $formatted,
            expiresIn: $ttl * 60,
            interval: $interval,
        );
    }

    /**
     * What to show on the verification page after the user typed a user code (any case, with or
     * without the dash). A wrong or expired code is a generic `invalid_grant`, and repeated wrong codes
     * from one throttle key (the signed-in user or the IP) are refused for a while.
     *
     * @param string|null $throttleKey who is guessing: pass the user id, or leave null for the request IP
     */
    public function resolveDeviceUserCode(string $userCode, ?string $throttleKey = null): OAuthDeviceCodeRequest
    {
        $this->assertDeviceEnabled();
        $row = $this->pendingDeviceCode($userCode, $throttleKey, false);

        $client = $this->clients->findActiveClient($row->client_id);

        if (! $client instanceof OAuthClient) {
            throw new OAuthInvalidGrantException('The code is invalid or has expired.');
        }

        return new OAuthDeviceCodeRequest($client, $row->scopes ?? [], $row->expires_at);
    }

    /**
     * The user approved the request on the verification page. The approver may narrow the scope
     * through `$consent`, never widen it.
     *
     * @throws OAuthInvalidGrantException for a wrong or expired code
     * @throws OAuthInvalidScopeException when `$consent` asks for more than the device did
     */
    public function approveDeviceCode(string $userCode, Authenticatable $user, ?OAuthConsentContext $consent = null, ?string $throttleKey = null): void
    {
        $this->assertDeviceEnabled();

        $row = DB::transaction(function () use ($userCode, $user, $consent, $throttleKey): OAuthDeviceCode {
            $row = $this->pendingDeviceCode($userCode, $throttleKey, true);
            $scopes = $row->scopes ?? [];

            if ($consent instanceof OAuthConsentContext) {
                if (array_diff($consent->scopes, $scopes) !== []) {
                    throw new OAuthInvalidScopeException('OAuth scope is not allowed for this request.');
                }

                $scopes = array_values(array_unique($consent->scopes));
            }

            $row->forceFill([
                'status' => 'approved',
                'user_type' => $user::class,
                'user_id' => (string) $user->getAuthIdentifier(),
                'scopes' => $scopes,
            ])->save();

            return $row;
        });

        Event::dispatch(new OAuthDeviceCodeApproved($row->id, $row->client_id, $row->user_type, $row->user_id === null ? null : (string) $row->user_id));
    }

    /** The user refused on the verification page: the device's next poll is `access_denied`. */
    public function denyDeviceCode(string $userCode, ?Authenticatable $user = null, ?string $throttleKey = null): void
    {
        $this->assertDeviceEnabled();

        $row = DB::transaction(function () use ($userCode, $throttleKey): OAuthDeviceCode {
            $row = $this->pendingDeviceCode($userCode, $throttleKey, true);
            $row->forceFill(['status' => 'denied'])->save();

            return $row;
        });

        Event::dispatch(new OAuthDeviceCodeDenied($row->id, $row->client_id, $user instanceof Authenticatable ? $user::class : null, $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : null));
    }

    private function assertDeviceEnabled(): void
    {
        if (! (bool) config('sp-jwt.oauth_server.device.enabled', false)) {
            throw new OAuthUnsupportedGrantTypeException('OAuth grant type is unsupported.');
        }
    }

    private function generateUserCode(): string
    {
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= self::USER_CODE_ALPHABET[random_int(0, strlen(self::USER_CODE_ALPHABET) - 1)];
        }

        return $code;
    }

    /** A user code as typed (any case, dash or spaces) reduced to its 8 letters, or '' when it cannot be one. */
    private function normalizeUserCode(string $userCode): string
    {
        $normalized = (string) preg_replace('/[^A-Z]/', '', strtoupper($userCode));

        return strlen($normalized) === 8 ? $normalized : '';
    }

    private function pendingDeviceCode(string $userCode, ?string $throttleKey, bool $lock): OAuthDeviceCode
    {
        $key = 'sp-oauth-device:' . ($throttleKey ?? (app()->bound('request') ? (string) request()->ip() : 'cli'));
        $max = max(1, (int) config('sp-jwt.oauth_server.device.max_user_code_attempts', 5));

        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new OAuthInvalidGrantException('Too many attempts. Try again later.');
        }

        $normalized = $this->normalizeUserCode($userCode);
        $query = OAuthDeviceCode::query()
            ->where('user_code_hash', $normalized === '' ? '' : $this->hasher->hash($normalized)['hash'])
            ->where('status', 'pending')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now());

        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        if (! $row instanceof OAuthDeviceCode) {
            // A miss counts against the guesser; a hit is never counted back, so a valid code of one's own
            // cannot be used to reset the count.
            RateLimiter::hit($key, 900);

            throw new OAuthInvalidGrantException('The code is invalid or has expired.');
        }

        return $row;
    }

    /**
     * RFC 8628 §3.4: the device polls with its device code. Not approved yet is `authorization_pending`,
     * polling faster than the interval is `slow_down` (and the interval grows by 5 seconds), a refusal is
     * `access_denied`, an old code is `expired_token`; an approved code gives tokens once.
     */
    private function issueDeviceCodeToken(Request $request): OAuthTokenResponse
    {
        $this->assertDeviceEnabled();

        $client = $this->authenticatedClient($request, self::DEVICE_GRANT);
        $deviceCode = $request->request->get('device_code');

        if (! is_string($deviceCode) || $deviceCode === '') {
            throw new InvalidArgumentException('device_code is required.');
        }

        try {
            [$publicId, $secret] = $this->parseToken($deviceCode);
        } catch (OAuthMalformedTokenException) {
            throw new OAuthInvalidGrantException('The device code is invalid.');
        }

        // The outcome is decided under a row lock and committed first; the refusals are thrown after it,
        // so the poll bookkeeping (last poll, longer interval) is not rolled back with them.
        // Checked before the transaction, so a refused resource does not consume the approval.
        $resource = OAuthResource::resolve($request->request->get('resource'));

        [$status, $token] = DB::transaction(function () use ($client, $publicId, $secret, $resource): array {
            $row = OAuthDeviceCode::query()->where('device_public_id', $publicId)->lockForUpdate()->first();

            if (! $row instanceof OAuthDeviceCode
                || $row->client_id !== $client->id
                || $row->consumed_at !== null
                || ! $this->hasher->verify($secret, $row->device_secret_hash, $row->hash_key_id)
            ) {
                return ['invalid', null];
            }

            if ($row->expires_at->isPast()) {
                return ['expired', null];
            }

            $now = now();

            if ($row->last_polled_at !== null && abs($row->last_polled_at->diffInSeconds($now)) < $row->interval_seconds) {
                $row->forceFill(['interval_seconds' => $row->interval_seconds + 5, 'last_polled_at' => $now])->save();

                return ['slow_down', null];
            }

            $row->last_polled_at = $now;

            if ($row->status === 'denied') {
                $row->forceFill(['consumed_at' => $now])->save();

                return ['denied', null];
            }

            if ($row->status !== 'approved') {
                $row->save();

                return ['pending', null];
            }

            $row->forceFill(['consumed_at' => $now])->save();
            $token = $this->issueTokenPair($client, self::DEVICE_GRANT, $row->scopes ?? [], [], $row->user_type, $row->user_id === null ? null : (string) $row->user_id, $resource);

            return ['ok', $token];
        });

        return match ($status) {
            'ok' => $token,
            'pending' => throw new OAuthAuthorizationPendingException('The user has not approved the request yet.'),
            'slow_down' => throw new OAuthSlowDownException('Polling too fast; wait longer between requests.'),
            'denied' => throw new OAuthAccessDeniedException('The user denied the request.'),
            'expired' => throw new OAuthExpiredTokenException('The device code has expired.'),
            default => throw new OAuthInvalidGrantException('The device code is invalid.'),
        };
    }

    private function issueRefreshToken(Request $request): OAuthTokenResponse
    {
        return DB::transaction(function () use ($request): OAuthTokenResponse {
            $client = $this->authenticatedClient($request, 'refresh_token');
            [$publicId, $secret] = $this->parseToken((string) $request->request->get('refresh_token'));
            $row = OAuthRefreshToken::query()
                ->where('client_id', $client->id)
                ->where('public_id', $publicId)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();

            if (! $row instanceof OAuthRefreshToken
                || $row->expires_at->isPast()
                || ! $this->hasher->verify($secret, $row->secret_hash, $row->hash_key_id)
            ) {
                throw new OAuthInvalidGrantException('OAuth refresh token is invalid.');
            }

            $resource = OAuthResource::inherit($row->resource, $request->request->get('resource'));
            $row->forceFill(['revoked_at' => now()])->save();

            return $this->issueTokenPair($client, 'refresh_token', $row->scopes ?? [], $row->claims ?? [], $row->user_type, $row->user_id === null ? null : (string) $row->user_id, $resource);
        });
    }

    private function authenticatedClient(Request $request, string $grant): OAuthClient
    {
        [$clientId, $clientSecret] = $this->clientCredentials($request);
        $client = $this->clients->findActiveClient($clientId);

        if (! $client instanceof OAuthClient || ! $client->allowsGrant($grant) || ! $this->clients->validateSecret($client, $clientSecret)) {
            throw new OAuthInvalidClientException('OAuth client is invalid.');
        }

        return $client;
    }

    /**
     * @return array<int, string|null>
     */
    private function clientCredentials(Request $request): array
    {
        $clientId = (string) $request->request->get('client_id', '');
        $clientSecret = $request->request->get('client_secret');

        if ($request->getUser() !== null) {
            $clientId = $request->getUser();
            $clientSecret = $request->getPassword();
        }

        if ($request->query->has('client_secret')) {
            throw new OAuthInvalidClientException('OAuth client secret is not accepted in the query string.');
        }

        return [$clientId, is_string($clientSecret) ? $clientSecret : null];
    }

    private function issueTokenPair(OAuthClient $client, string $grant, array $scopes, array $claims, ?string $userType, ?string $userId, ?string $resource = null): OAuthTokenResponse
    {
        $access = $this->createAccessToken($client, $grant, $scopes, $claims, $userType, $userId, resource: $resource);
        $refresh = null;

        if ($client->allowsGrant('refresh_token')) {
            $refresh = $this->createRefreshToken($access['record'], $client, $scopes, $claims, $userType, $userId, $resource);
        }

        return new OAuthTokenResponse(
            accessToken: $access['plaintext'],
            tokenType: 'Bearer',
            expiresIn: max(0, (int) now()->diffInSeconds($access['record']->expires_at, false)),
            refreshToken: $refresh,
            scopes: $scopes,
        );
    }

    /**
     * @param array<string, string> $claims
     */
    private function issueAccessToken(OAuthClient $client, string $grant, array $scopes, array $claims, ?string $userType = null, ?string $userId = null, ?string $resource = null): OAuthTokenResponse
    {
        $access = $this->createAccessToken($client, $grant, $scopes, $claims, $userType, $userId, resource: $resource);

        return new OAuthTokenResponse(
            accessToken: $access['plaintext'],
            tokenType: 'Bearer',
            expiresIn: max(0, (int) now()->diffInSeconds($access['record']->expires_at, false)),
            scopes: $scopes,
        );
    }

    /**
     * Only written when bound, so an app that has not run the migration yet keeps working.
     *
     * @return array{resource?: string}
     */
    private function resourceColumn(?string $resource): array
    {
        return $resource === null ? [] : ['resource' => $resource];
    }

    /** The normal lifetime, but never later than $notAfter (an exchanged token does not outlive its subject). */
    private function accessExpiry(?CarbonInterface $notAfter): CarbonInterface
    {
        $expires = now()->addMinutes((int) config('sp-jwt.oauth_server.access_token_ttl_minutes', 60));

        return $notAfter instanceof CarbonInterface && $notAfter->lessThan($expires) ? $notAfter : $expires;
    }

    /** @return array{plaintext: string, record: OAuthAccessToken}
     * @param array<string, string> $claims */
    private function createAccessToken(OAuthClient $client, string $grant, array $scopes, array $claims, ?string $userType, ?string $userId, ?CarbonInterface $notAfter = null, ?string $resource = null): array
    {
        [$publicId, $secret, $plaintext] = $this->makeOpaqueToken('spoat');
        $hash = $this->hasher->hash($secret);
        $record = OAuthAccessToken::query()->create([
            'id' => (string) Str::uuid(),
            'client_id' => $client->id,
            'user_type' => $userType,
            'user_id' => $userId,
            'grant_type' => $grant,
            'public_id' => $publicId,
            'secret_hash' => $hash['hash'],
            'hash_key_id' => $hash['hash_key_id'],
            'scopes' => array_values($scopes),
            'claims' => $claims,
            'expires_at' => $this->accessExpiry($notAfter),
            ...$this->resourceColumn($resource),
        ]);

        Event::dispatch(new OAuthTokenIssued($record));

        return ['plaintext' => $plaintext, 'record' => $record];
    }

    private function createRefreshToken(OAuthAccessToken $access, OAuthClient $client, array $scopes, array $claims, ?string $userType, ?string $userId, ?string $resource = null): string
    {
        [$publicId, $secret, $plaintext] = $this->makeOpaqueToken('sport');
        $hash = $this->hasher->hash($secret);
        OAuthRefreshToken::query()->create([
            'id' => (string) Str::uuid(),
            'access_token_id' => $access->id,
            'client_id' => $client->id,
            'user_type' => $userType,
            'user_id' => $userId,
            'public_id' => $publicId,
            'secret_hash' => $hash['hash'],
            'hash_key_id' => $hash['hash_key_id'],
            'scopes' => array_values($scopes),
            'claims' => $claims,
            'expires_at' => now()->addDays((int) config('sp-jwt.oauth_server.refresh_token_ttl_days', 30)),
            ...$this->resourceColumn($resource),
        ]);

        return $plaintext;
    }

    /**
     * Strict PKCE (`oauth_server.pkce_strict`): every client sends a challenge, only the
     * S256 method is accepted, and the verifier must have the RFC 7636 shape.
     */
    private function pkceStrict(): bool
    {
        return (bool) config('sp-jwt.oauth_server.pkce_strict', false);
    }

    private function validPkce(OAuthAuthorizationCode $code, string $verifier): bool
    {
        if ($code->code_challenge === null) {
            return true;
        }

        if ($verifier === '') {
            return false;
        }

        // RFC 7636 §4.1: 43 to 128 characters of the unreserved set.
        if ($this->pkceStrict() && preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) !== 1) {
            return false;
        }

        $actual = $code->code_challenge_method === 'S256'
            ? rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')
            : $verifier;

        return hash_equals($code->code_challenge, $actual);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function makeOpaqueToken(string $prefix): array
    {
        $publicId = $prefix . '_' . Str::lower(Str::random(24));
        $secret = bin2hex(random_bytes(32));

        return [$publicId, $secret, $publicId . '.' . $secret];
    }

    private function publicId(string $token): string
    {
        return $this->parseToken($token)[0];
    }

    /** @return array{0: string, 1: string} */
    private function parseToken(string $token): array
    {
        $parts = explode('.', $token, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new OAuthMalformedTokenException('OAuth token is malformed.');
        }

        return [$parts[0], $parts[1]];
    }
}
