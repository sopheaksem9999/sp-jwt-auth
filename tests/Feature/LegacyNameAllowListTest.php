<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use SplFileInfo;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The package names itself `sp-jwt`. Every remaining `sp-jwt-auth` in shipped code is a deliberate,
 * backward-compatible keep. A new occurrence must be added here on purpose.
 */
final class LegacyNameAllowListTest extends TestCase
{
    /** @var list<string> substrings that may contain the legacy name, in shipped code */
    private const array ALLOWED = [
        "'sp-jwt-auth:",                 // deprecated command aliases (SPAPI-146)
        'sopheak/sp-jwt-auth',           // composer package name
        '@sokpheak/sp-jwt-auth',         // npm client package
        '/.well-known/sp-jwt-auth/jwks.json', // public JWKS URL, clients depend on it
        "'sp-jwt-auth.jwks'",            // route name
        "'sp-jwt-auth.otp.created'",     // event name host apps listen to
        'sp-jwt-auth.jwks',
        'LEGACY_KEY =',                  // McpJsonConfig / ConfigNamespace legacy constants
        'LEGACY_NAME =',
        'relativeLegacy:',               // AgentCommand legacy asset locations
        "basename(\$dir) === 'sp-jwt-auth'",
        'sp-jwt-auth-config',            // legacy publish tags
        'sp-jwt-auth-migrations',
        'sp-jwt-auth.php',               // legacy host config file name
    ];

    public function test_remaining_legacy_names_are_only_the_kept_list(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];

        foreach (['src', 'routes', 'config', 'guidelines', 'skills', 'boot.json'] as $path) {
            $full = $root . '/' . $path;
            $files = is_dir($full)
                ? iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS)))
                : [new SplFileInfo($full)];

            foreach ($files as $file) {
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (! str_contains($line, 'sp-jwt-auth')) {
                        continue;
                    }

                    $allowed = (bool) preg_match('/^\s*(\*|\/\/).*legacy/i', $line); // explanatory comments
                    foreach (self::ALLOWED as $needle) {
                        if (str_contains($line, $needle)) {
                            $allowed = true;
                            break;
                        }
                    }

                    if (! $allowed) {
                        $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1) . ' ' . trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, "Unexpected legacy sp-jwt-auth mentions:\n" . implode("\n", $offenders));
    }
}
