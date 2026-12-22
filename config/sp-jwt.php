<?php

declare(strict_types=1);

return [
    'guard' => env('SP_JWT_GUARD', 'api'),
    'driver' => env('SP_JWT_DRIVER', 'sp-jwt'),
    'user_provider' => env('SP_JWT_USER_PROVIDER', 'users'),
    'id_type' => env('SP_JWT_ID_TYPE', 'integer'),

    'issuer' => env('SP_JWT_ISSUER', env('APP_URL')),
    'audience' => env('SP_JWT_AUDIENCE'),
    'algorithm' => env('SP_JWT_ALGORITHM', 'RS256'),

    'access_ttl_minutes' => (int) env('SP_JWT_ACCESS_TTL_MINUTES', 15),
    'refresh_ttl_days' => (int) env('SP_JWT_REFRESH_TTL_DAYS', 60),
    // Minimum minutes between last_used_at writes per token/key. 0 = every request (default). Recommended: 5.
    'last_used_interval_minutes' => (int) env('SP_JWT_LAST_USED_INTERVAL_MINUTES', 0),
    'clock_skew_seconds' => (int) env('SP_JWT_CLOCK_SKEW_SECONDS', 60),

    'reuse_detection' => env('SP_JWT_REUSE_DETECTION', 'revoke_session'),

    'keys' => [
        'active_kid' => env('SP_JWT_ACTIVE_KID', env('SP_JWT_KEY_ID')),
        'previous_kids' => array_values(array_filter(explode(',', (string) env('SP_JWT_PREVIOUS_KIDS', '')))),
        'compromised_kids' => array_values(array_filter(explode(',', (string) env('SP_JWT_COMPROMISED_KIDS', '')))),
        'jwks_enabled' => filter_var(env('SP_JWT_JWKS_ENABLED', true), FILTER_VALIDATE_BOOL),
        'jwks_route' => env('SP_JWT_JWKS_ROUTE', '/.well-known/sp-jwt-auth/jwks.json'),
        'items' => array_filter([
            env('SP_JWT_ACTIVE_KID', env('SP_JWT_KEY_ID')) => [
                'state' => 'active',
                'private_key_path' => env('SP_JWT_PRIVATE_KEY_PATH') ? base_path((string) env('SP_JWT_PRIVATE_KEY_PATH')) : null,
                'public_key_path' => env('SP_JWT_PUBLIC_KEY_PATH') ? base_path((string) env('SP_JWT_PUBLIC_KEY_PATH')) : null,
            ],
        ], static fn (string|int $key): bool => (string) $key !== '', ARRAY_FILTER_USE_KEY),
    ],

    'hash_keys' => [
        'active_id' => env('SP_JWT_HASH_KEY_ID', 'default'),
        'items' => [
            'default' => [
                'state' => 'active',
                'key' => env('SP_JWT_REFRESH_HASH_KEY'),
            ],
        ],
    ],

    'mfa' => [
        'enabled' => filter_var(env('SP_JWT_MFA_ENABLED', false), FILTER_VALIDATE_BOOL),
        'challenge_ttl_minutes' => (int) env('SP_JWT_MFA_CHALLENGE_TTL_MINUTES', 5),
        'otp' => [
            'enabled' => filter_var(env('SP_JWT_OTP_ENABLED', false), FILTER_VALIDATE_BOOL),
            'ttl_minutes' => (int) env('SP_JWT_OTP_TTL_MINUTES', 5),
            'digits' => (int) env('SP_JWT_OTP_DIGITS', 6),
            'max_attempts' => (int) env('SP_JWT_OTP_MAX_ATTEMPTS', 5),
            'resend_cooldown_seconds' => (int) env('SP_JWT_OTP_RESEND_COOLDOWN_SECONDS', 60),
        ],
        // Authenticator-app codes (RFC 6238). The secret is encrypted with its own key, never APP_KEY:
        // generate one with `php -r "echo 'base64:'.base64_encode(random_bytes(32));"`.
        'totp' => [
            'enabled' => filter_var(env('SP_JWT_TOTP_ENABLED', false), FILTER_VALIDATE_BOOL),
            'encryption_key' => env('SP_JWT_TOTP_ENCRYPTION_KEY'),
            'issuer' => env('SP_JWT_TOTP_ISSUER', env('APP_NAME', 'Laravel')),
            'digits' => (int) env('SP_JWT_TOTP_DIGITS', 6),
            'period' => (int) env('SP_JWT_TOTP_PERIOD', 30),
            // Steps accepted either side of the current one (clock drift).
            'window' => (int) env('SP_JWT_TOTP_WINDOW', 1),
            'max_attempts' => (int) env('SP_JWT_TOTP_MAX_ATTEMPTS', 5),
            'lockout_minutes' => (int) env('SP_JWT_TOTP_LOCKOUT_MINUTES', 15),
            'recovery_codes' => (int) env('SP_JWT_TOTP_RECOVERY_CODES', 10),
        ],
    ],

    'first_factor_otp' => [
        'enabled' => filter_var(env('SP_JWT_FFOTP_ENABLED', false), FILTER_VALIDATE_BOOL),
        'route_prefix' => env('SP_JWT_FFOTP_ROUTE_PREFIX', 'otp'),
        'digits' => (int) env('SP_JWT_FFOTP_DIGITS', 6),
        'ttl_minutes' => (int) env('SP_JWT_FFOTP_TTL_MINUTES', 5),
        'max_attempts' => (int) env('SP_JWT_FFOTP_MAX_ATTEMPTS', 5),
        'resend_cooldown_seconds' => (int) env('SP_JWT_FFOTP_RESEND_COOLDOWN_SECONDS', 60),
        'default_scopes' => ['*'],
        'purposes' => [],
        'requested_types' => [],
        'test_mode' => filter_var(env('SP_JWT_FFOTP_TEST_MODE', false), FILTER_VALIDATE_BOOL),
        'test_code' => env('SP_JWT_FFOTP_TEST_CODE'),
        'test_codes' => env('SP_JWT_FFOTP_TEST_CODES', ''),
        'limits' => [
            'request_per_destination' => (int) env('SP_JWT_FFOTP_LIMIT_REQUEST_DESTINATION', 5),
            'request_per_ip' => (int) env('SP_JWT_FFOTP_LIMIT_REQUEST_IP', 20),
            'verify_per_ip' => (int) env('SP_JWT_FFOTP_LIMIT_VERIFY_IP', 30),
            'decay_minutes' => (int) env('SP_JWT_FFOTP_LIMIT_DECAY_MINUTES', 60),
            // Set each policy to ['max_attempts' => 30, 'decay_seconds' => 3600].
            // Null preserves the legacy count and shared decay window above.
            'send_per_destination' => null,
            'send_per_ip' => null,
            'sms_per_project' => null,
        ],
        'message_template' => [
            'sms' => env('SP_JWT_FFOTP_SMS_TEMPLATE', 'Your {app} verification code is {code}. Valid for {ttl} minutes.'),
            'email' => env('SP_JWT_FFOTP_EMAIL_TEMPLATE', 'Your {app} verification code is {code}. Valid for {ttl} minutes.'),
        ],
        'user_model' => env('SP_JWT_FFOTP_USER_MODEL'),
        'destination_columns' => ['phone' => 'phone', 'email' => 'email'],
        'requested_type_column' => env('SP_JWT_FFOTP_REQUESTED_TYPE_COLUMN', 'type'),
        'response_envelope' => env('SP_JWT_FFOTP_RESPONSE_ENVELOPE', 'raw'),
        'user_resource' => env('SP_JWT_FFOTP_USER_RESOURCE'),
    ],

    'token_endpoints' => [
        'enabled' => filter_var(env('SP_JWT_TOKEN_ENDPOINTS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'route_prefix' => env('SP_JWT_TOKEN_ENDPOINTS_ROUTE_PREFIX', 'auth'),
        'response_envelope' => env('SP_JWT_TOKEN_ENDPOINTS_RESPONSE_ENVELOPE', 'raw'),
        // body (default) | cookie (refresh token only in an httpOnly cookie) | both (migration).
        'refresh_transport' => env('SP_JWT_REFRESH_TRANSPORT', 'body'),
        'refresh_cookie' => [
            'name' => env('SP_JWT_REFRESH_COOKIE_NAME', 'sp_refresh_token'),
            'path' => env('SP_JWT_REFRESH_COOKIE_PATH'), // default: /{route_prefix}/token
            'domain' => env('SP_JWT_REFRESH_COOKIE_DOMAIN'),
            'same_site' => env('SP_JWT_REFRESH_COOKIE_SAME_SITE', 'strict'), // strict | lax | none
            'secure' => filter_var(env('SP_JWT_REFRESH_COOKIE_SECURE', true), FILTER_VALIDATE_BOOL),
        ],
        // Double-submit CSRF for cookie-borne refresh/revoke: a JS-readable cookie whose value
        // must be echoed in the header. A mismatch returns 403.
        'csrf' => [
            'enabled' => filter_var(env('SP_JWT_REFRESH_CSRF_ENABLED', true), FILTER_VALIDATE_BOOL),
            'header' => env('SP_JWT_REFRESH_CSRF_HEADER', 'X-SP-CSRF'),
            'cookie' => env('SP_JWT_REFRESH_CSRF_COOKIE', 'sp_csrf'),
        ],
    ],

    // Optional device registry and device-scoped tokens (pre-login / guest sessions).
    'devices' => [
        'enabled' => filter_var(env('SP_JWT_DEVICES_ENABLED', false), FILTER_VALIDATE_BOOL),
        'route_prefix' => env('SP_JWT_DEVICES_ROUTE_PREFIX', 'auth'),
        'platforms' => ['web', 'ios', 'android', 'desktop'],
        'default_scopes' => ['device'],
        'rate_limit' => ['per_minute' => (int) env('SP_JWT_DEVICES_RATE_LIMIT', 10)],
        'attestation' => [
            'required' => filter_var(env('SP_JWT_DEVICES_ATTESTATION_REQUIRED', false), FILTER_VALIDATE_BOOL),
            'on_authenticate' => false,
        ],
        'prune_inactive_days' => (int) env('SP_JWT_DEVICES_PRUNE_INACTIVE_DAYS', 180),
    ],

    'email_verification' => [
        'enabled' => filter_var(env('SP_JWT_EMAIL_VERIFICATION_ENABLED', false), FILTER_VALIDATE_BOOL),
        'ttl_minutes' => (int) env('SP_JWT_EMAIL_VERIFICATION_TTL_MINUTES', 60),
    ],

    'password_reset' => [
        'enabled' => filter_var(env('SP_JWT_PASSWORD_RESET_ENABLED', false), FILTER_VALIDATE_BOOL),
        'ttl_minutes' => (int) env('SP_JWT_PASSWORD_RESET_TTL_MINUTES', 60),
        'max_attempts' => (int) env('SP_JWT_PASSWORD_RESET_MAX_ATTEMPTS', 5),
    ],

    'api_keys' => [
        'enabled' => filter_var(env('SP_JWT_API_KEYS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'prefix' => env('SP_JWT_API_KEY_PREFIX', 'spak'),
        'environment' => env('SP_JWT_API_KEY_ENVIRONMENT', 'live'),
        'default_ttl_days' => env('SP_JWT_API_KEY_DEFAULT_TTL_DAYS'),
        'max_ttl_days' => (int) env('SP_JWT_API_KEY_MAX_TTL_DAYS', 365),
        'allow_never_expires' => filter_var(env('SP_JWT_API_KEY_ALLOW_NEVER_EXPIRES', false), FILTER_VALIDATE_BOOL),
        'public_id_length' => 16,
        'secret_bytes' => 32,
    ],

    'external_identities' => [
        'enabled' => filter_var(env('SP_JWT_EXTERNAL_IDENTITIES_ENABLED', false), FILTER_VALIDATE_BOOL),
        'store_provider_tokens' => filter_var(env('SP_JWT_EXTERNAL_STORE_PROVIDER_TOKENS', false), FILTER_VALIDATE_BOOL),
        'encrypt_provider_tokens' => filter_var(env('SP_JWT_EXTERNAL_ENCRYPT_PROVIDER_TOKENS', true), FILTER_VALIDATE_BOOL),
        'providers' => [],
    ],

    // Off by default. Fire NewDeviceLogin when a user signs in from a device (or IP + user agent) they have not used before.
    'new_device_event' => filter_var(env('SP_JWT_NEW_DEVICE_EVENT', false), FILTER_VALIDATE_BOOL),

    // Opt-in routes for a signed-in user to list and sign out their own sessions:
    // GET {prefix}, DELETE {prefix} (all but this one), DELETE {prefix}/{id}, DELETE {prefix}/devices/{deviceId}.
    'session_routes' => [
        'enabled' => filter_var(env('SP_JWT_SESSION_ROUTES_ENABLED', false), FILTER_VALIDATE_BOOL),
        'route_prefix' => env('SP_JWT_SESSION_ROUTES_PREFIX', 'auth/sessions'),
        // Extra middleware (a throttle, for example) after auth:{guard}.
        'middleware' => [],
    ],

    'oauth_server' => [
        'enabled' => filter_var(env('SP_JWT_OAUTH_SERVER_ENABLED', false), FILTER_VALIDATE_BOOL),
        'route_prefix' => env('SP_JWT_OAUTH_ROUTE_PREFIX', 'oauth'),
        'access_token_ttl_minutes' => (int) env('SP_JWT_OAUTH_ACCESS_TOKEN_TTL_MINUTES', 60),
        'refresh_token_ttl_days' => (int) env('SP_JWT_OAUTH_REFRESH_TOKEN_TTL_DAYS', 30),
        'auth_code_ttl_minutes' => (int) env('SP_JWT_OAUTH_AUTH_CODE_TTL_MINUTES', 10),
        'require_pkce_for_public_clients' => filter_var(env('SP_JWT_OAUTH_REQUIRE_PKCE_FOR_PUBLIC_CLIENTS', true), FILTER_VALIDATE_BOOL),
        // Strict PKCE (OAuth 2.1): every client sends a challenge, only S256 is accepted, and the verifier must be 43-128 unreserved characters. Off keeps today's behaviour.
        'pkce_strict' => filter_var(env('SP_JWT_OAUTH_PKCE_STRICT', false), FILTER_VALIDATE_BOOL),
        'issuer' => env('SP_JWT_OAUTH_ISSUER', env('SP_JWT_ISSUER', env('APP_URL'))),
        // true keeps the pre-0.1.25 response shapes (framework error bodies, camelCase introspection).
        'legacy_responses' => filter_var(env('SP_JWT_OAUTH_LEGACY_RESPONSES', false), FILTER_VALIDATE_BOOL),
        // Off by default. Put the client's owner (owner_type, owner_id) in client_credentials token claims.
        'owner_claims' => filter_var(env('SP_JWT_OAUTH_OWNER_CLAIMS', false), FILTER_VALIDATE_BOOL),
        // Token exchange (RFC 8693): trade an access token for a narrower one. Off by default; a client also
        // needs the grant `urn:ietf:params:oauth:grant-type:token-exchange` in its allowed_grants.
        'token_exchange' => [
            'enabled' => filter_var(env('SP_JWT_OAUTH_TOKEN_EXCHANGE_ENABLED', false), FILTER_VALIDATE_BOOL),
            // How many exchanges deep a token may be (an exchange of an exchange is depth 2).
            'max_depth' => (int) env('SP_JWT_OAUTH_TOKEN_EXCHANGE_MAX_DEPTH', 2),
        ],
        // Device authorization grant (RFC 8628) for CLI and TV apps that cannot open a browser. Off by default;
        // a client also needs the grant `urn:ietf:params:oauth:grant-type:device_code` in its allowed_grants.
        'device' => [
            'enabled' => filter_var(env('SP_JWT_OAUTH_DEVICE_ENABLED', false), FILTER_VALIDATE_BOOL),
            'ttl_minutes' => (int) env('SP_JWT_OAUTH_DEVICE_TTL_MINUTES', 15),
            'interval_seconds' => (int) env('SP_JWT_OAUTH_DEVICE_INTERVAL_SECONDS', 5),
            // The page where the user types the code (yours). Defaults to url('/device').
            'verification_uri' => env('SP_JWT_OAUTH_DEVICE_VERIFICATION_URI'),
            // Wrong user codes allowed per throttle key (the user or IP) in 15 minutes.
            'max_user_code_attempts' => (int) env('SP_JWT_OAUTH_DEVICE_MAX_USER_CODE_ATTEMPTS', 5),
        ],
        'scopes' => [],
        // What MCP connectors (claude.ai, ChatGPT) need. All off by default.
        // RFC 8414 metadata is served once the URL of your consent page is set.
        'authorization_endpoint' => env('SP_JWT_OAUTH_AUTHORIZATION_ENDPOINT'),
        // RFC 7591 registration at POST {prefix}/register: anonymous callers get a public PKCE client.
        'dcr' => [
            'enabled' => filter_var(env('SP_JWT_OAUTH_DCR_ENABLED', false), FILTER_VALIDATE_BOOL),
            // Comma separated. Empty allows any HTTPS or loopback redirect URI.
            'allowed_redirect_hosts' => env('SP_JWT_OAUTH_DCR_ALLOWED_REDIRECT_HOSTS'),
            // The most a registered client can ever be granted, comma separated.
            'allowed_scopes' => env('SP_JWT_OAUTH_DCR_ALLOWED_SCOPES'),
            'rate_limit_per_minute' => (int) env('SP_JWT_OAUTH_DCR_RATE_LIMIT_PER_MINUTE', 10),
        ],
        // RFC 8707: the resource URIs tokens may be bound to, comma separated. Empty and not required: ignored.
        'resources' => env('SP_JWT_OAUTH_RESOURCES'),
        'require_resource' => filter_var(env('SP_JWT_OAUTH_REQUIRE_RESOURCE', false), FILTER_VALIDATE_BOOL),
        // Ignore requested scopes, instead of refusing them, when neither this config nor the client lists any.
        'accept_unlisted_scopes' => filter_var(env('SP_JWT_OAUTH_ACCEPT_UNLISTED_SCOPES', false), FILTER_VALIDATE_BOOL),
    ],

    'optional_modules' => [
        'account_security' => false,
        'api_keys' => false,
        'external_identity' => false,
        'oauth_server' => false,
    ],
];
