<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Sopheak\JwtAuth\DTO\OAuthClientData;
use Sopheak\JwtAuth\Services\OAuthClientRepository;

/**
 * RFC 7591 Dynamic Client Registration. The caller is anonymous, so it only ever
 * gets a public PKCE client with the code and refresh grants, scopes capped to
 * `dcr.allowed_scopes` and redirect URIs that are HTTPS or loopback.
 */
final class OAuthRegistration
{
    private const int MAX_REDIRECT_URIS = 10;

    private const int MAX_URI_BYTES = 2048;

    private const array GRANTS = ['authorization_code', 'refresh_token'];

    public static function register(OAuthClientRepository $clients, Request $request): JsonResponse
    {
        // Read the JSON itself: the app's global trimming middleware would otherwise repair a URI.
        $body = json_decode((string) $request->getContent(), true);
        if (! is_array($body)) {
            return self::error('invalid_client_metadata', 'The request body must be a JSON object.');
        }

        $uris = $body['redirect_uris'] ?? null;
        if (! is_array($uris) || $uris === [] || count($uris) > self::MAX_REDIRECT_URIS) {
            return self::error('invalid_redirect_uri', 'redirect_uris must list 1 to ' . self::MAX_REDIRECT_URIS . ' URIs.');
        }

        $hosts = array_map(strtolower(...), OAuthSettings::items('dcr.allowed_redirect_hosts'));
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! self::validRedirectUri($uri) || ($hosts !== [] && ! in_array(strtolower((string) parse_url($uri, PHP_URL_HOST)), $hosts, true))) {
                return self::error('invalid_redirect_uri', 'Each redirect URI must be an allowed HTTPS or loopback URI without credentials or a fragment.');
            }
        }

        if (($body['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            return self::error('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method "none") can register.');
        }

        $name = $body['client_name'] ?? 'MCP client';
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 255) {
            return self::error('invalid_client_metadata', 'client_name must be 1 to 255 characters.');
        }

        $allowed = OAuthSettings::items('dcr.allowed_scopes');
        $requested = is_string($body['scope'] ?? null) ? explode(' ', $body['scope']) : [];
        // Never beyond the cap; a request naming nothing inside it gets the cap.
        $scopes = array_values(array_intersect($allowed, $requested)) ?: $allowed;

        $client = $clients->createClient(new OAuthClientData(
            name: $name,
            redirectUris: array_values($uris),
            allowedGrants: self::GRANTS,
            allowedScopes: $scopes,
            confidential: false,
        ))->client;

        return response()->json([
            'client_id' => $client->id,
            'client_id_issued_at' => $client->created_at->getTimestamp(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => self::GRANTS,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => implode(' ', $scopes),
        ], 201, ['Cache-Control' => 'no-store']);
    }

    public static function validRedirectUri(string $uri): bool
    {
        // parse_url() forgives what a browser reads differently, so refuse it as text first.
        if ($uri === '' || strlen($uri) > self::MAX_URI_BYTES || preg_match('/[\x00-\x20\x7f\\\\\#*]/', $uri) === 1) {
            return false;
        }

        if (preg_match('#^(https?)://[^/?]#i', $uri) !== 1) {
            return false;
        }

        $parts = parse_url($uri);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return strtolower($parts['scheme']) === 'https'
            || in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private static function error(string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], 400, ['Cache-Control' => 'no-store']);
    }
}
