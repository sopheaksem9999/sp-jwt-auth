<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Support;

use JsonException;

/**
 * Read-modify-write of the package entry in .mcp.json. Other servers are preserved. A legacy
 * (pre-rename) entry is migrated to `sp-jwt`; both keys never coexist after a merge.
 */
final class McpJsonConfig
{
    public const string KEY = 'sp-jwt';

    public const string LEGACY_KEY = 'sp-jwt-auth';

    public const array ENTRY = [
        'type' => 'stdio',
        'command' => 'php',
        'args' => ['artisan', 'sp-jwt:mcp'],
    ];

    /**
     * @return 'created'|'added'|'migrated'|'updated'|'unchanged'|null null on unparseable JSON or write failure
     */
    public static function merge(string $path): ?string
    {
        $config = ['mcpServers' => []];
        $existed = file_exists($path);

        if ($existed) {
            $config = self::read($path);

            if ($config === null) {
                return null;
            }

            if (! isset($config['mcpServers']) || ! is_array($config['mcpServers'])) {
                $config['mcpServers'] = [];
            }
        }

        $hadLegacy = array_key_exists(self::LEGACY_KEY, $config['mcpServers']);
        $current = $config['mcpServers'][self::KEY] ?? null;

        if ($current === self::ENTRY && ! $hadLegacy) {
            return 'unchanged';
        }

        unset($config['mcpServers'][self::LEGACY_KEY]);
        $config['mcpServers'][self::KEY] = self::ENTRY;

        if (! self::write($path, $config)) {
            return null;
        }

        return match (true) {
            $hadLegacy && $current === null => 'migrated',
            $current !== null => 'updated',
            $existed => 'added',
            default => 'created',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function read(string $path): ?array
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function write(string $path, array $data): bool
    {
        try {
            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return file_put_contents($path, $encoded . PHP_EOL) !== false;
    }
}
