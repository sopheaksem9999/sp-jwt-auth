<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Support;

use Illuminate\Contracts\Foundation\Application;

/**
 * Config namespace migration: the package configures itself under `sp-jwt`.
 *
 * Host apps that still use the old `sp-jwt-auth` key (a published config/sp-jwt-auth.php or
 * runtime-set values) keep working. Precedence, lowest to highest:
 *
 *   package defaults  <  legacy `sp-jwt-auth` values  <  `sp-jwt` values
 *
 * The merge is shallow per top-level key, like Laravel's mergeConfigFrom(). The effective result
 * is also mirrored back to the legacy key so host code that still reads it sees the same values.
 */
final class ConfigNamespace
{
    public const string NAME = 'sp-jwt';

    public const string LEGACY_NAME = 'sp-jwt-auth';

    public const string LEGACY_DETECTED = 'sp-jwt.legacy_config_detected';

    public static function merge(Application $app, string $defaultsPath): void
    {
        $config = $app->make('config');

        /** @var array<string, mixed> $defaults */
        $defaults = require $defaultsPath;
        $legacy = $config->get(self::LEGACY_NAME);
        $current = $config->get(self::NAME);

        $effective = array_merge(
            $defaults,
            is_array($legacy) ? $legacy : [],
            is_array($current) ? $current : [],
        );

        // A cached config already contains the mirrored legacy key, so only the file proves legacy use there.
        $detected = file_exists(config_path(self::LEGACY_NAME . '.php'))
            || (! $app->configurationIsCached() && is_array($legacy) && $legacy !== []);

        $app->instance(self::LEGACY_DETECTED, $detected);

        $config->set(self::NAME, $effective);
        $config->set(self::LEGACY_NAME, $effective);
    }

    public static function legacyDetected(Application $app): bool
    {
        return $app->bound(self::LEGACY_DETECTED) && $app->make(self::LEGACY_DETECTED) === true;
    }
}
