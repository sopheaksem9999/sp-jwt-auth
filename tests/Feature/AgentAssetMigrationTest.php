<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Sopheak\JwtAuth\Tests\TestCase;

final class AgentAssetMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        foreach (['skills/sp-jwt/SKILL.md', 'skills/sp-jwt-auth/SKILL.md', 'rules/sp-jwt.md', 'rules/sp-jwt-auth.md'] as $file) {
            @unlink(base_path('.agents/' . $file));
        }

        foreach (['skills/sp-jwt', 'skills/sp-jwt-auth', 'skills', 'rules', ''] as $dir) {
            @rmdir(base_path(rtrim('.agents/' . $dir, '/')));
        }

        @unlink(base_path('.mcp.json'));
    }

    private function seedAgentFile(string $relative, string $content): void
    {
        $path = base_path('.agents/' . $relative);
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }

    public function test_package_ships_sp_jwt_named_assets(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertFileExists($root . '/guidelines/sp-jwt.md');
        $this->assertFileExists($root . '/skills/sp-jwt/SKILL.md');
        $this->assertFileDoesNotExist($root . '/guidelines/sp-jwt-auth.md');
        $this->assertFileDoesNotExist($root . '/skills/sp-jwt-auth/SKILL.md');

        $manifest = json_decode((string) file_get_contents($root . '/boot.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('guidelines/sp-jwt-auth.md', json_encode($manifest));
    }

    public function test_old_rules_and_skill_files_are_moved_with_their_content(): void
    {
        $this->seedAgentFile('rules/sp-jwt-auth.md', 'my custom rules');
        $this->seedAgentFile('skills/sp-jwt-auth/SKILL.md', 'my custom skill');

        $this->artisan('sp-jwt:agent')->assertExitCode(0);

        $this->assertFileDoesNotExist(base_path('.agents/rules/sp-jwt-auth.md'));
        $this->assertFileDoesNotExist(base_path('.agents/skills/sp-jwt-auth/SKILL.md'));
        $this->assertDirectoryDoesNotExist(base_path('.agents/skills/sp-jwt-auth'));
        $this->assertSame('my custom rules', file_get_contents(base_path('.agents/rules/sp-jwt.md')));
        $this->assertSame('my custom skill', file_get_contents(base_path('.agents/skills/sp-jwt/SKILL.md')));
    }

    public function test_force_overwrites_with_package_content_and_removes_the_old_file(): void
    {
        $this->seedAgentFile('rules/sp-jwt-auth.md', 'old');
        $this->seedAgentFile('rules/sp-jwt.md', 'new custom');

        $this->artisan('sp-jwt:agent', ['--force' => true, '--rules' => true])->assertExitCode(0);

        $this->assertFileDoesNotExist(base_path('.agents/rules/sp-jwt-auth.md'));
        $this->assertStringContainsString('sp-jwt', (string) file_get_contents(base_path('.agents/rules/sp-jwt.md')));
        $this->assertStringNotContainsString('new custom', (string) file_get_contents(base_path('.agents/rules/sp-jwt.md')));
    }

    public function test_without_force_an_existing_new_file_is_kept_and_the_old_one_untouched(): void
    {
        $this->seedAgentFile('rules/sp-jwt-auth.md', 'old');
        $this->seedAgentFile('rules/sp-jwt.md', 'new custom');

        $this->artisan('sp-jwt:agent', ['--rules' => true])->assertExitCode(0);

        $this->assertSame('new custom', file_get_contents(base_path('.agents/rules/sp-jwt.md')));
        $this->assertSame('old', file_get_contents(base_path('.agents/rules/sp-jwt-auth.md')));
    }
}
