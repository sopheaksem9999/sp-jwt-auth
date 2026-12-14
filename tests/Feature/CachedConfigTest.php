<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Sopheak\JwtAuth\Support\ConfigNamespace;
use Sopheak\JwtAuth\Tests\TestCase;

/**
 * `php artisan config:cache` makes Laravel load config from one cached array instead of the files.
 * The legacy `sp-jwt-auth` values then arrive already mirrored, so the namespace merge must stay
 * idempotent and the legacy-detection flag must not change because of the cache.
 */
final class CachedConfigTest extends TestCase
{
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        // Legacy host values: the merge must let the legacy value beat the package default,
        // and the `sp-jwt` value beat the legacy one.
        $app['config']->set('sp-jwt-auth.refresh_ttl_days', 7);
        $app['config']->set('sp-jwt-auth.access_ttl_minutes', 10);
        $app['config']->set('sp-jwt.access_ttl_minutes', 20);
    }

    protected function tearDown(): void
    {
        // A cache file in the Testbench skeleton would be loaded by every later test app.
        @unlink($this->app->getCachedConfigPath());

        parent::tearDown();
    }

    public function test_namespace_merge_is_idempotent_when_config_is_cached(): void
    {
        $this->assertSame(0, Artisan::call('config:cache'));
        $this->assertFileExists($this->app->getCachedConfigPath());

        $this->refreshApplication();

        $this->assertTrue($this->app->configurationIsCached());
        $this->assertSame(7, config('sp-jwt.refresh_ttl_days'), 'legacy value beats the package default');
        $this->assertSame(20, config('sp-jwt.access_ttl_minutes'), 'sp-jwt value beats the legacy value');
        $this->assertSame(20, config('sp-jwt-auth.access_ttl_minutes'), 'legacy key mirrors the effective config');
        $this->assertFalse(ConfigNamespace::legacyDetected($this->app), 'the cache hides the legacy file, so no detection');

        // The test environment writes sp-jwt keys after the cached boot, so the merged state
        // already holds the current values. Merging again must leave it unchanged.
        $before = config('sp-jwt');
        $defaults = dirname(__DIR__, 2) . '/config/sp-jwt.php';

        ConfigNamespace::merge($this->app, $defaults);
        ConfigNamespace::merge($this->app, $defaults);

        $this->assertSame($before, config('sp-jwt'));
        $this->assertSame(config('sp-jwt'), config('sp-jwt-auth'));
        $this->assertFalse(ConfigNamespace::legacyDetected($this->app));
    }

    public function test_validate_still_runs_and_skips_the_deprecation_notice_when_config_is_cached(): void
    {
        Artisan::call('config:cache');
        $this->refreshApplication();

        Artisan::call('sp-jwt:validate');

        $this->assertStringNotContainsString('deprecated', Artisan::output());
    }
}
