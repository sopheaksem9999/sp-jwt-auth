<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RFC 8707: the resource a code or token was issued for. Null means unbound. */
return new class () extends Migration {
    private const array TABLES = ['sp_oauth_auth_codes', 'sp_oauth_access_tokens', 'sp_oauth_refresh_tokens'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'resource')) {
                Schema::table($name, static function (Blueprint $table): void {
                    $table->string('resource', 2048)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'resource')) {
                Schema::table($name, static function (Blueprint $table): void {
                    $table->dropColumn('resource');
                });
            }
        }
    }
};
