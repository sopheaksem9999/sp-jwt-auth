<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Sopheak\JwtAuth\Support\OAuthSettings;

// RFC 8414 metadata. The consent page is the app's, so there is nothing to advertise without its URL.
foreach (['oauth-authorization-server', 'openid-configuration'] as $document) {
    Route::get('/.well-known/' . $document, static function () {
        $prefix = trim((string) config('sp-jwt.oauth_server.route_prefix', 'oauth'), '/');
        $dcr = OAuthSettings::dcrEnabled();
        $scopes = $dcr ? OAuthSettings::items('dcr.allowed_scopes') : [];

        return response()->json(array_filter([
            'issuer' => (string) config('sp-jwt.oauth_server.issuer'),
            'authorization_endpoint' => (string) config('sp-jwt.oauth_server.authorization_endpoint'),
            'token_endpoint' => url($prefix . '/token'),
            'registration_endpoint' => $dcr ? url($prefix . '/register') : null,
            'revocation_endpoint' => url($prefix . '/revoke'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            // With registration on, offering a secret method leads connectors to ask for one and fail.
            'token_endpoint_auth_methods_supported' => $dcr ? ['none'] : ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => $scopes,
        ], static fn (mixed $value): bool => $value !== null && $value !== []));
    });
}
