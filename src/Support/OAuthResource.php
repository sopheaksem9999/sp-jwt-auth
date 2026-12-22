<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Support;

use Sopheak\JwtAuth\Exceptions\OAuthInvalidTargetException;

/**
 * RFC 8707 resource indicators. Off until `oauth_server.resources` or
 * `require_resource` is set: the parameter is then ignored and nothing is bound.
 */
final class OAuthResource
{
    /**
     * The resource a new code or token is bound to.
     *
     * @throws OAuthInvalidTargetException
     */
    public static function resolve(mixed $requested): ?string
    {
        $allowed = OAuthSettings::items('resources');
        $required = (bool) config('sp-jwt.oauth_server.require_resource', false);

        if ($allowed === [] && ! $required) {
            return null;
        }

        if ($requested === null || $requested === '') {
            if ($required) {
                throw new OAuthInvalidTargetException('The resource parameter is required.');
            }

            return null;
        }

        if (! is_string($requested) || ! self::canonical($requested) || ($allowed !== [] && ! in_array($requested, $allowed, true))) {
            throw new OAuthInvalidTargetException('The requested resource is not allowed.');
        }

        return $requested;
    }

    /**
     * A later step of a grant keeps the resource it started with: it may repeat
     * it, never change or add one.
     *
     * @throws OAuthInvalidTargetException
     */
    public static function inherit(?string $bound, mixed $requested): ?string
    {
        $active = $bound !== null || OAuthSettings::items('resources') !== [] || (bool) config('sp-jwt.oauth_server.require_resource', false);

        if ($active && $requested !== null && $requested !== '' && $requested !== $bound) {
            throw new OAuthInvalidTargetException('The resource does not match the one this grant was issued for.');
        }

        if ($bound === null && (bool) config('sp-jwt.oauth_server.require_resource', false)) {
            throw new OAuthInvalidTargetException('This grant is not bound to a resource; authorize again.');
        }

        return $bound;
    }

    /** An absolute URI without a fragment or whitespace. */
    private static function canonical(string $resource): bool
    {
        return strlen($resource) <= 2048
            && preg_match('#^[a-z][a-z0-9+.\-]*://[^\s\#/][^\s\#]*$#i', $resource) === 1;
    }
}
