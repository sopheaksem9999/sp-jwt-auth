<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Sopheak\JwtAuth\Tests\TestCase;

final class ConfigNamespaceTest extends TestCase
{
    public function test_package_defaults_are_merged_under_the_sp_jwt_key(): void
    {
        $this->assertSame('sp-jwt', config('sp-jwt.driver'));
        $this->assertSame(15, config('sp-jwt.access_ttl_minutes'));
        $this->assertSame('https://jwt-auth.test', config('sp-jwt.issuer'));
    }

    public function test_legacy_key_mirrors_the_effective_config_for_host_code_that_still_reads_it(): void
    {
        $this->assertSame('sp-jwt', config('sp-jwt-auth.driver'));
        $this->assertSame(60, config('sp-jwt-auth.refresh_ttl_days'));
    }

    public function test_publish_tags_exist_for_new_and_legacy_names(): void
    {
        $groups = ServiceProvider::$publishGroups;

        $this->assertArrayHasKey('sp-jwt-config', $groups);
        $this->assertArrayHasKey('sp-jwt-migrations', $groups);
        $this->assertArrayHasKey('sp-jwt-auth-config', $groups);
        $this->assertArrayHasKey('sp-jwt-auth-migrations', $groups);
        $this->assertContains(config_path('sp-jwt.php'), $groups['sp-jwt-config']);
        $this->assertSame($groups['sp-jwt-config'], $groups['sp-jwt-auth-config']);
    }

    public function test_validate_does_not_emit_a_deprecation_notice_without_legacy_config(): void
    {
        Artisan::call('sp-jwt:validate');

        $this->assertStringNotContainsString('deprecated', Artisan::output());
    }
}
