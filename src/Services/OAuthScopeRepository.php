<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Services;

use Sopheak\JwtAuth\Exceptions\OAuthInvalidScopeException;
use Sopheak\JwtAuth\Models\OAuthClient;

final class OAuthScopeRepository
{
    public function parse(?string $scope): array
    {
        if ($scope === null || trim($scope) === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', trim($scope)), static fn (string $item): bool => $item !== ''));
    }

    public function validateForClient(OAuthClient $client, array $scopes): array
    {
        // Connectors send scopes such as `openid` that a server without scopes has never heard of.
        if ((bool) config('sp-jwt.oauth_server.accept_unlisted_scopes', false)
            && (array) config('sp-jwt.oauth_server.scopes', []) === []
            && ($client->allowed_scopes ?? []) === []) {
            return [];
        }

        foreach ($scopes as $scope) {
            if (! is_string($scope) || $scope === '' || ! $client->allowsScope($scope)) {
                throw new OAuthInvalidScopeException('OAuth scope is not allowed for this client.');
            }
        }

        return array_values(array_unique($scopes));
    }
}
