<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Console;

use Illuminate\Console\Command;
use Sopheak\JwtAuth\Support\McpJsonConfig;

final class AgentCommand extends Command
{
    protected $signature = 'sp-jwt:agent
        {--force : Overwrite existing agent files}
        {--skill : Install agent skill only}
        {--rules : Install agent rules/guidelines only}
        {--mcp : Configure MCP entry only}
        {--all : Install skill, rules, and MCP entry (default)}';

    protected $description = 'Set up AI agent skills, rules, and MCP configuration on demand';

    protected $aliases = ['sp-jwt:agent-init', 'sp-jwt-auth:agent', 'sp-jwt-auth:agent-init'];

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $onlySkill = (bool) $this->option('skill');
        $onlyRules = (bool) $this->option('rules');
        $onlyMcp = (bool) $this->option('mcp');

        $runAll = (bool) $this->option('all') || (! $onlySkill && ! $onlyRules && ! $onlyMcp);

        $this->info('Configuring sp-jwt agent assets...');
        $this->newLine();

        $success = true;

        if ($runAll || $onlySkill) {
            $this->installSkill($force);
        }

        if ($runAll || $onlyRules) {
            $this->installRules($force);
        }

        if (($runAll || $onlyMcp) && ! $this->mergeMcpConfig()) {
            $this->error('Could not update .mcp.json (unparseable JSON or write failure).');
            $success = false;
        }

        $this->newLine();
        $this->info('Running setup validation...');
        $this->call('sp-jwt:validate');
        $this->newLine();

        $this->line('Agent setup complete.');
        $this->line('  • Skill: `.agents/skills/sp-jwt/SKILL.md`');
        $this->line('  • Rules: `.agents/rules/sp-jwt.md`');
        $this->line('  • MCP server: `sp-jwt` in `.mcp.json`');

        return $success ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Install the sp-jwt development skill into .agents/skills/. A skill installed under the
     * legacy sp-jwt-auth name is moved to the new location (never duplicated).
     */
    private function installSkill(bool $force): void
    {
        $this->installAsset(
            label: 'skill',
            source: __DIR__ . '/../../skills/sp-jwt/SKILL.md',
            relativeDestination: '.agents/skills/sp-jwt/SKILL.md',
            relativeLegacy: '.agents/skills/sp-jwt-auth/SKILL.md',
            force: $force,
        );
    }

    /**
     * Install sp-jwt guidelines/rules into .agents/rules/. A rules file installed under the
     * legacy sp-jwt-auth name is moved to the new location (never duplicated).
     */
    private function installRules(bool $force): void
    {
        $this->installAsset(
            label: 'rules',
            source: __DIR__ . '/../../guidelines/sp-jwt.md',
            relativeDestination: '.agents/rules/sp-jwt.md',
            relativeLegacy: '.agents/rules/sp-jwt-auth.md',
            force: $force,
        );
    }

    private function installAsset(string $label, string $source, string $relativeDestination, string $relativeLegacy, bool $force): void
    {
        $destination = base_path($relativeDestination);
        $legacy = base_path($relativeLegacy);
        $noun = ucfirst($label === 'skill' ? 'agent skill' : 'agent rules');

        if (! is_file($source)) {
            $this->warn(sprintf('  ⚠ Agent %s template not found at [%s].', $label === 'skill' ? 'skill' : 'guidelines', $source));

            return;
        }

        if (! is_dir(dirname($destination))) {
            mkdir(dirname($destination), 0777, true);
        }

        if (file_exists($destination) && ! $force) {
            $this->line(sprintf('  → %s already exists at [%s] (use --force to overwrite).', $noun, $relativeDestination));

            return;
        }

        if (is_file($legacy) && ! file_exists($destination) && ! $force) {
            rename($legacy, $destination);
            $this->removeEmptyDir(dirname($legacy));
            $this->info(sprintf('  ✓ Moved %s from the legacy [%s] to [%s].', strtolower($noun), $relativeLegacy, $relativeDestination));

            return;
        }

        copy($source, $destination);

        if (is_file($legacy)) {
            unlink($legacy);
            $this->removeEmptyDir(dirname($legacy));
        }

        $this->info(sprintf('  ✓ Installed %s to [%s].', strtolower($noun), $relativeDestination));
    }

    private function removeEmptyDir(string $dir): void
    {
        if (is_dir($dir) && count(scandir($dir) ?: []) === 2 && basename($dir) === 'sp-jwt-auth') {
            rmdir($dir);
        }
    }

    /**
     * Read-modify-write merge of the sp-jwt entry into .mcp.json. A legacy
     * (pre-rename) entry is migrated to sp-jwt, never kept alongside it.
     */
    private function mergeMcpConfig(): bool
    {
        $result = McpJsonConfig::merge(base_path('.mcp.json'));

        if ($result === null) {
            return false;
        }

        match ($result) {
            'unchanged' => $this->line('  → [sp-jwt] entry in .mcp.json already up to date.'),
            'migrated' => $this->info('  ✓ Migrated the legacy MCP entry to [sp-jwt] in .mcp.json.'),
            default => $this->info('  ✓ Added [sp-jwt] MCP server entry to .mcp.json.'),
        };

        return true;
    }
}
