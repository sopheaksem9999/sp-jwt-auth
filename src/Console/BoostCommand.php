<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Console;

use Illuminate\Console\Command;
use Sopheak\JwtAuth\Support\McpJsonConfig;

final class BoostCommand extends Command
{
    protected $signature = 'sp-jwt:boost';

    /** Deprecated alias kept for backward compatibility. */
    protected $aliases = ['sp-jwt-auth:boost'];

    protected $description = 'Merge the sp-jwt MCP server into .mcp.json and validate the setup';

    public function handle(): int
    {
        $this->info('Merging the [sp-jwt] MCP server into .mcp.json...');
        $merged = $this->mergeMcpConfig();

        if (! $merged) {
            $this->error('Could not update .mcp.json (unparseable JSON or write failure).');
            $this->line('Fix .mcp.json manually, then re-run this command.');

            return self::FAILURE;
        }

        $this->info('Running setup validation...');
        $this->newLine();
        $this->call('sp-jwt:validate');
        $this->newLine();

        $this->line('Next steps:');
        $this->line('  • Run `php artisan sp-jwt:agent` to install the agent skill and rules.');
        $this->line('  • If you use Laravel Boost, re-run `php artisan sp-jwt:boost` if Boost regenerates .mcp.json.');

        return self::SUCCESS;
    }

    /**
     * Read-modify-write merge of the sp-jwt entry into .mcp.json, preserving every
     * other server (laravel-boost included). Creates the file when missing, migrates
     * a legacy sp-jwt-auth entry, and is idempotent when the entry already matches.
     */
    private function mergeMcpConfig(): bool
    {
        $result = McpJsonConfig::merge(base_path('.mcp.json'));

        if ($result === null) {
            return false;
        }

        $this->line(match ($result) {
            'unchanged' => '  → [sp-jwt] entry already present and up to date.',
            'migrated' => '  → Migrated the legacy MCP entry to [sp-jwt] in .mcp.json (existing servers preserved).',
            default => '  → Added the [sp-jwt] MCP server to .mcp.json (existing servers preserved).',
        });

        return true;
    }
}
