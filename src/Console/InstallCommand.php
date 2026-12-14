<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Console;

use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    protected $signature = 'sp-jwt:install {--keys : Generate local key files after publishing config and migrations}';

    /** Deprecated alias kept for backward compatibility. */
    protected $aliases = ['sp-jwt-auth:install'];

    protected $description = 'Publish sp-jwt configuration and migrations.';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'sp-jwt-config']);
        $this->call('vendor:publish', ['--tag' => 'sp-jwt-migrations']);

        if ($this->option('keys')) {
            $this->call('sp-jwt:keys', ['--generate' => true]);
        }

        return self::SUCCESS;
    }
}
