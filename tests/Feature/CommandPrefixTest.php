<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use FilesystemIterator;
use SplFileInfo;
use Illuminate\Contracts\Console\Kernel;
use Sopheak\JwtAuth\Tests\TestCase;

final class CommandPrefixTest extends TestCase
{
    private const array NAMES = [
        'setup', 'install', 'validate', 'keys', 'jwks', 'prune', 'prune-devices', 'mcp', 'boost', 'agent', 'agent-init',
    ];

    protected function tearDown(): void
    {
        @unlink(base_path('.mcp.json'));
        @unlink(base_path('boost.json'));

        parent::tearDown();
    }

    public function test_every_command_resolves_under_both_prefixes(): void
    {
        $all = $this->app->make(Kernel::class)->all();

        foreach (self::NAMES as $name) {
            $this->assertArrayHasKey('sp-jwt:' . $name, $all, "sp-jwt:{$name} missing");
            $this->assertArrayHasKey('sp-jwt-auth:' . $name, $all, "sp-jwt-auth:{$name} missing");
            $this->assertSame($all['sp-jwt:' . $name], $all['sp-jwt-auth:' . $name], "{$name} prefixes must resolve to one command");
        }
    }

    public function test_new_prefix_is_the_primary_name(): void
    {
        $all = $this->app->make(Kernel::class)->all();

        foreach (['setup', 'install', 'validate', 'keys', 'jwks', 'prune', 'prune-devices', 'mcp', 'boost', 'agent'] as $name) {
            $this->assertSame('sp-jwt:' . $name, $all['sp-jwt:' . $name]->getName());
            $this->assertContains('sp-jwt-auth:' . $name, $all['sp-jwt:' . $name]->getAliases());
        }
    }

    public function test_exit_codes_match_under_both_prefixes(): void
    {
        $this->artisan('sp-jwt:keys')->assertExitCode(1);
        $this->artisan('sp-jwt-auth:keys')->assertExitCode(1);
        $this->artisan('sp-jwt:install')->assertExitCode(0);
        $this->artisan('sp-jwt-auth:install')->assertExitCode(0);
    }

    public function test_generated_mcp_entry_uses_new_prefix(): void
    {
        $this->artisan('sp-jwt:boost')->assertExitCode(0);

        $mcp = json_decode((string) file_get_contents(base_path('.mcp.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['artisan', 'sp-jwt:mcp'], $mcp['mcpServers']['sp-jwt-auth']['args']);
    }

    public function test_generated_text_does_not_use_old_prefix(): void
    {
        foreach (['src/Console', 'guidelines', 'skills', 'boot.json'] as $path) {
            $full = dirname(__DIR__, 2) . '/' . $path;
            $files = is_dir($full)
                ? iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS)))
                : [new SplFileInfo($full)];

            foreach ($files as $file) {
                $text = (string) file_get_contents($file->getPathname());
                $text = str_replace(["'sp-jwt-auth:", 'sopheak/sp-jwt-auth:'], '', $text); // alias declarations, composer constraint
                $this->assertStringNotContainsString('sp-jwt-auth:', $text, $file->getPathname());
            }
        }
    }
}
