<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Support;

/** Reads of `sp-jwt.oauth_server.*` shared by registration, metadata and resource binding. */
final class OAuthSettings
{
    /**
     * A list, or the comma separated string an env variable gives.
     *
     * @return list<string>
     */
    public static function items(string $key): array
    {
        $value = config('sp-jwt.oauth_server.' . $key);
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn (mixed $item): string => trim((string) $item), $items), static fn (string $item): bool => $item !== ''));
    }

    public static function dcrEnabled(): bool
    {
        return (bool) config('sp-jwt.oauth_server.dcr.enabled', false);
    }
}
