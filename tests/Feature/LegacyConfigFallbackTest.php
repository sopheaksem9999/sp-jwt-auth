<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Sopheak\JwtAuth\Tests\TestCase;

/** A host app that still configures the package under the old sp-jwt-auth key. */
final class LegacyConfigFallbackTest extends TestCase
{
    /** Runs before service providers register, like a host config/sp-jwt-auth.php being loaded. */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('sp-jwt-auth.guard', 'legacy-guard');
        $app['config']->set('sp-jwt-auth.access_ttl_minutes', 99);
        $app['config']->set('sp-jwt-auth.issuer', 'https://legacy.test');
        // The host also pre-sets the new key; it must win over the legacy value.
        $app['config']->set('sp-jwt.access_ttl_minutes', 7);
    }

    public function test_legacy_values_fill_gaps_the_new_key_does_not_set(): void
    {
        $this->assertSame('legacy-guard', config('sp-jwt.guard'));
    }

    public function test_new_key_wins_when_both_are_present(): void
    {
        $this->assertSame(7, config('sp-jwt.access_ttl_minutes'));
        // TestCase sets the issuer on the new key; the legacy issuer must lose.
        $this->assertSame('https://jwt-auth.test', config('sp-jwt.issuer'));
    }

    public function test_package_defaults_still_fill_remaining_gaps(): void
    {
        $this->assertSame(60, config('sp-jwt.refresh_ttl_days'));
        $this->assertSame('sp-jwt', config('sp-jwt.driver'));
    }

    public function test_legacy_key_reads_see_the_effective_values(): void
    {
        $this->assertSame(7, config('sp-jwt-auth.access_ttl_minutes'));
        $this->assertSame('legacy-guard', config('sp-jwt-auth.guard'));
    }

    public function test_validate_emits_the_deprecation_notice_once(): void
    {
        Artisan::call('sp-jwt:validate');
        $output = Artisan::output();

        $this->assertSame(1, substr_count($output, 'config/sp-jwt-auth.php is deprecated'));
        $this->assertStringContainsString('config/sp-jwt.php', $output);
    }

    public function test_validate_json_stays_machine_readable_and_lists_the_deprecation(): void
    {
        Artisan::call('sp-jwt:validate', ['--json' => true]);

        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('deprecations', $report);
        $this->assertNotEmpty($report['deprecations']);
    }

    public function test_request_paths_never_emit_the_notice(): void
    {
        $this->getJson('/.well-known/sp-jwt-auth/jwks.json')
            ->assertOk()
            ->assertDontSee('deprecated');
    }
}
