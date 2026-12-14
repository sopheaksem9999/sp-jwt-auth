<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Sopheak\JwtAuth\Tests\TestCase;

final class McpEntryMigrationTest extends TestCase
{
    private const array OLD = ['type' => 'stdio', 'command' => 'php', 'args' => ['artisan', 'sp-jwt-auth:mcp']];

    protected function tearDown(): void
    {
        @unlink(base_path('.mcp.json'));

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function readMcp(): array
    {
        return json_decode((string) file_get_contents(base_path('.mcp.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function seedMcp(array $servers): void
    {
        file_put_contents(base_path('.mcp.json'), json_encode(['mcpServers' => $servers]));
    }

    /** @return array<string, array{0: string}> */
    public static function commands(): array
    {
        return ['boost' => ['sp-jwt:boost'], 'agent --mcp' => ['sp-jwt:agent']];
    }

    /** @dataProvider commands */
    public function test_existing_old_entry_is_migrated_never_duplicated(string $command): void
    {
        $this->seedMcp(['other' => ['type' => 'stdio'], 'sp-jwt-auth' => self::OLD]);

        $this->artisan($command)->assertExitCode(0);

        $servers = $this->readMcp()['mcpServers'];
        $this->assertArrayHasKey('sp-jwt', $servers);
        $this->assertArrayNotHasKey('sp-jwt-auth', $servers);
        $this->assertArrayHasKey('other', $servers);
        $this->assertSame(['artisan', 'sp-jwt:mcp'], $servers['sp-jwt']['args']);
    }

    /** @dataProvider commands */
    public function test_when_both_entries_exist_only_the_new_one_remains(string $command): void
    {
        $this->seedMcp(['sp-jwt-auth' => self::OLD, 'sp-jwt' => ['type' => 'stdio', 'command' => 'php', 'args' => ['artisan', 'sp-jwt:mcp']]]);

        $this->artisan($command)->assertExitCode(0);

        $servers = $this->readMcp()['mcpServers'];
        $this->assertSame(['sp-jwt'], array_keys($servers));
    }

    /** @dataProvider commands */
    public function test_fresh_install_writes_only_the_new_key(string $command): void
    {
        $this->artisan($command)->assertExitCode(0);

        $this->assertSame(['sp-jwt'], array_keys($this->readMcp()['mcpServers']));
    }
}
