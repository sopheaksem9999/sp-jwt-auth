---
title: "OAuth Server"
description: "Enable third-party OAuth clients with authorization-code + PKCE and client credentials."
---

# OAuth Server

OAuth server mode is optional and disabled by default. It is for third-party clients, consent, and integration APIs.

OAuth server tokens use separate `sp_oauth_*` tables and `sp.oauth` middleware. They do not share first-party `sp_jwt_*` token storage.

## Enable OAuth Server Mode

```env
SP_JWT_OAUTH_SERVER_ENABLED=true
```

Routes are registered under `oauth_server.route_prefix`, default `oauth`.

## Create a Client

```php
use Sopheak\JwtAuth\DTO\OAuthClientData;
use Sopheak\JwtAuth\Services\OAuthClientRepository;

$secret = app(OAuthClientRepository::class)->createClient(new OAuthClientData(
    name: 'ERP Connector',
    redirectUris: ['https://client.example/callback'],
    allowedGrants: ['authorization_code', 'refresh_token'],
    allowedScopes: ['invoices.read'],
));
```

Confidential client secrets are returned once and stored as HMAC hashes.

## Authorization Code + PKCE

Validate the incoming authorization request:

```php
$authorization = app(OAuthServerService::class)
    ->validateAuthorizationRequest($request);
```

After the app-owned consent UI approves access:

```php
use Sopheak\JwtAuth\DTO\OAuthConsentContext;

$code = app(OAuthServerService::class)->approveAuthorizationRequest(
    $authorization,
    $user,
    new OAuthConsentContext(scopes: ['invoices.read'], remember: true),
);
```

The client exchanges the code at:

```text
POST /oauth/token
```

Authorization codes are one-time use and expire quickly.

## Client Credentials

Create a client with `client_credentials` grant:

```php
$secret = app(OAuthClientRepository::class)->createClient(new OAuthClientData(
    name: 'M2M Client',
    allowedGrants: ['client_credentials'],
    allowedScopes: ['invoices.read'],
));
```

The token endpoint accepts:

```text
grant_type=client_credentials
client_id=...
client_secret=...
scope=invoices.read
```

Client-credentials tokens authenticate as clients, not users.

### Which tenant does a machine client act for?

Give the client an owner and turn on `oauth_server.owner_claims` (`SP_JWT_OAUTH_OWNER_CLAIMS=true`, off by default so existing tokens do not change), and the token carries it. A resource server reads `owner_type` and `owner_id` from `$principal->claims` (and from the introspection response) and restricts the call to that company, without a `company:5` scope convention:

```php
new OAuthClientData(
    name: 'Company 5 integration',
    allowedGrants: ['client_credentials'],
    allowedScopes: ['invoices.read'],
    ownerType: App\Models\Company::class,
    ownerId: '5',
);

// in a route behind sp.oauth
$claims = request()->attributes->get('sp_oauth_principal')->claims;
// ['owner_type' => 'App\\Models\\Company', 'owner_id' => '5']
```

A client without an owner gets no claims, with or without the option.

## Device Authorization Grant (RFC 8628)

For CLI, TV and kiosk apps that cannot open a browser: the device shows a short code, the user approves it on a phone or computer, and the device polls for tokens. Off by default:

```env
SP_JWT_OAUTH_DEVICE_ENABLED=true
SP_JWT_OAUTH_DEVICE_VERIFICATION_URI=https://app.example.com/device
```

Give the client the grant (a public client needs no secret) and run `php artisan migrate` (a table `sp_oauth_device_codes` is created; only hashes are stored):

```php
new OAuthClientData(
    name: 'Command line tool',
    allowedGrants: ['urn:ietf:params:oauth:grant-type:device_code', 'refresh_token'],
    allowedScopes: ['invoices.read'],
    confidential: false,
);
```

**1. The device asks for a code**

```text
POST /oauth/device_authorization
client_id=...&scope=invoices.read
```

The answer is `device_code`, `user_code` (shown as `XXXX-XXXX`, consonants only), `verification_uri`, `verification_uri_complete`, `expires_in` (900) and `interval` (5). The device shows the user code and the URI, and keeps the device code.

**2. The user approves on your verification page.** The page is yours (it needs a signed-in user), and it calls the service:

```php
$oauth = app(OAuthServerService::class);

// After the user typed the code (any case, with or without the dash):
$request = $oauth->resolveDeviceUserCode($input, throttleKey: (string) $user->getAuthIdentifier());
// $request->client->name, $request->scopes: show them and ask.

$oauth->approveDeviceCode($input, $user);   // or with an OAuthConsentContext to approve fewer scopes
$oauth->denyDeviceCode($input, $user);
```

A wrong or expired code is a generic `invalid_grant`. Repeated wrong codes from one throttle key (default: the request IP) are refused for 15 minutes (`max_user_code_attempts`, default 5); a right code never resets the count. The approver can narrow the scopes through the consent, never widen them.

**3. The device polls** `POST /oauth/token` with `grant_type=urn:ietf:params:oauth:grant-type:device_code`, `client_id` and `device_code`, every `interval` seconds:

| Answer | Meaning |
| --- | --- |
| `authorization_pending` | Not approved yet: keep polling. |
| `slow_down` | Polled inside the interval: the interval grows by 5 seconds. |
| `access_denied` | The user refused. |
| `expired_token` | Too late: start again. |
| `invalid_grant` | Wrong, already used or another client's device code. |
| tokens | Approved: the access token (and a refresh token when the client has `refresh_token`), once. |

Events: `OAuthDeviceCodeApproved` and `OAuthDeviceCodeDenied` (ids only, never a code). Expired rows stay in the table; delete them with your own scheduled query on `expires_at`.

## Token Exchange (RFC 8693)

A service that holds a user's access token can trade it for a **narrower** one, so a downstream service or an AI agent gets only what it needs. Off by default:

```env
SP_JWT_OAUTH_TOKEN_EXCHANGE_ENABLED=true
SP_JWT_OAUTH_TOKEN_EXCHANGE_MAX_DEPTH=2
```

The calling client needs the grant, and (optionally) the clients whose tokens it may exchange. Its own tokens are always allowed; any other client's tokens are refused unless listed:

```php
new OAuthClientData(
    name: 'Reporting agent',
    allowedGrants: ['urn:ietf:params:oauth:grant-type:token-exchange'],
    allowedScopes: ['invoices.read'],
    exchangeSubjectClients: [$webAppClient->id],
);
```

Run `php artisan migrate` (a nullable `exchange_subject_clients` column is added to `sp_oauth_clients`).

```text
POST /oauth/token
grant_type=urn:ietf:params:oauth:grant-type:token-exchange
client_id=...&client_secret=...
subject_token=<the user's access token>
subject_token_type=urn:ietf:params:oauth:token-type:access_token
scope=invoices.read
```

What the server enforces, none of it advisory:

- **Scope only shrinks.** The requested scopes must be a subset of the subject token's *and* of the calling client's allowed scopes (`invalid_scope` otherwise). Without `scope`, the token gets what both allow.
- **Lifetime only shortens.** The new token expires with the normal lifetime or the subject's expiry, whichever is earlier.
- **Same user.** The new token belongs to the same user (or to no user, for a machine token). Its claims keep the subject's and add `act` (`{ client_id }`, nested one level per exchange), `exchanged_from` (the subject token id) and `exchange_depth`.
- **A depth limit** (`max_depth`, default 2): an exchange of an exchange is depth 2, and one more is refused (`invalid_grant`).
- **No refresh token** is issued.
- A subject token that is unknown, revoked, expired or not the caller's to exchange all answer the same `invalid_grant`.

Listen to `OAuthTokenExchanged` (`accessToken`, `subjectTokenId`, `clientId`) for audit. Limits: the response has no `issued_token_type`, and revoking the subject token later does not revoke tokens already exchanged from it (they end at the subject's expiry at the latest), so keep access token lifetimes short.

## Strict PKCE

By default a public client must send a PKCE challenge and a confidential client may skip it, and the `plain` method is accepted. For OAuth 2.1 behaviour set `oauth_server.pkce_strict` (`SP_JWT_OAUTH_PKCE_STRICT=true`): every client must send a `code_challenge`, only `S256` is accepted, and the `code_verifier` at the token endpoint must be 43 to 128 characters from `A-Z a-z 0-9 - . _ ~` (RFC 7636 section 4.1), otherwise the code is refused as an invalid grant. Turn it on only after your clients send S256 challenges.

## MCP Connectors (claude.ai, ChatGPT)

All of this is off by default.

```bash
SP_JWT_OAUTH_SERVER_ENABLED=true
SP_JWT_OAUTH_ISSUER=https://api.example.com
SP_JWT_OAUTH_AUTHORIZATION_ENDPOINT=https://app.example.com/oauth/authorize  # your consent page
SP_JWT_OAUTH_DCR_ENABLED=true
SP_JWT_OAUTH_DCR_ALLOWED_SCOPES=mcp:read,mcp:write
SP_JWT_OAUTH_DCR_ALLOWED_REDIRECT_HOSTS=claude.ai,chatgpt.com   # empty: any HTTPS or loopback URI
SP_JWT_OAUTH_RESOURCES=https://api.example.com/api/v1/mcp
SP_JWT_OAUTH_PKCE_STRICT=true
```

Run `php artisan migrate` after upgrading: binding a token to a resource needs the new `resource` columns.

**Metadata (RFC 8414).** With the authorization endpoint set, `GET /.well-known/oauth-authorization-server` and `/.well-known/openid-configuration` describe the server. With registration on, only the `none` client authentication method is advertised. If `laravel/mcp`'s Passport discovery is also on, both claim these paths: use one.

**Registration (RFC 7591).** `POST /oauth/register` is anonymous, so it only creates public PKCE clients with the code and refresh grants. Scopes are capped to `dcr.allowed_scopes` (a request naming none of them gets the whole cap). Redirect URIs must be HTTPS or loopback HTTP, without credentials, fragments or wildcards. It is rate limited per IP (`dcr.rate_limit_per_minute`, default 10). Anyone can choose the client name, so show the redirect host on your consent page, and set the host allowlist where you can. Registered clients are not pruned.

**Resource binding (RFC 8707).** With `resources` or `require_resource` set, `resource` is validated at authorize and token time and stored on codes and tokens. A refresh or exchange keeps it and cannot change it. A grant issued without one cannot be refreshed once `require_resource` is on.

The package records the binding; your resource server enforces it:

```php
$principal = app(OAuthServerService::class)->validateResourceToken($request->bearerToken());
abort_unless($principal->resource === 'https://api.example.com/api/v1/mcp', 401);
```

`sp.oauth` middleware does not check `resource`.

**Unlisted scopes.** `SP_JWT_OAUTH_ACCEPT_UNLISTED_SCOPES=true` ignores requested scopes such as `openid` instead of refusing them, only when neither `oauth_server.scopes` nor the client lists any.

## Protect Resource Routes

```php
Route::middleware(['sp.oauth', 'sp.oauth.scope:invoices.read'])
    ->get('/partner/invoices', Controller::class);
```

Available middleware:

- `sp.oauth`
- `sp.oauth.scope:<scope>`
- `sp.oauth.any_scope:<scope1>,<scope2>`
- `sp.oauth.client:<client_id>`

## Revoke and Introspect

```php
app(OAuthServerService::class)->revokeToken($token);

$payload = app(OAuthServerService::class)->introspect($token);
```

## Endpoint behaviour

- `POST /oauth/token`, `/oauth/revoke` and `/oauth/introspect` return RFC 6749 §5.2 errors (`{"error": "invalid_client", "error_description": "…"}`) with the right status: `401 invalid_client`, `400 unsupported_grant_type`, `400 invalid_scope`, `400 invalid_grant`.
- `/oauth/revoke` and `/oauth/introspect` require **client authentication** (HTTP Basic or `client_id` / `client_secret` in the body). A client only revokes or introspects its **own** tokens; any other or malformed token is a no-op on revoke and `{"active": false}` on introspect.
- Introspection returns RFC 7662 members: `active`, `scope` (space-separated), `client_id`, `sub`, `token_type`, `exp` (epoch seconds), `jti`.
- Set `SP_JWT_OAUTH_LEGACY_RESPONSES=true` to keep the pre-0.1.25 response shapes while you migrate clients (client authentication stays required).
- Resource routes behind `sp.oauth` answer `401` for a missing, malformed or inactive bearer token.
