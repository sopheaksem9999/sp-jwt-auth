<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Sopheak\JwtAuth\Tests\TestCase;

/** Legacy-only host: feature flags set under the old key still switch routes on. */
final class LegacyConfigOnlyTest extends TestCase
{
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('sp-jwt-auth.token_endpoints.enabled', true);
    }

    public function test_legacy_token_endpoint_flag_is_honoured(): void
    {
        $this->assertTrue(config('sp-jwt.token_endpoints.enabled'));
        $this->postJson('/auth/token/refresh')->assertStatus(422);
    }
}
