<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The clients whose access tokens this client may exchange (RFC 8693). Null or empty means
// only its own tokens. Unused unless sp-jwt-auth.oauth_server.token_exchange.enabled is true.
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sp_oauth_clients', function (Blueprint $table): void {
            $table->json('exchange_subject_clients')->nullable()->after('allowed_scopes');
        });
    }

    public function down(): void
    {
        Schema::table('sp_oauth_clients', function (Blueprint $table): void {
            $table->dropColumn('exchange_subject_clients');
        });
    }
};
