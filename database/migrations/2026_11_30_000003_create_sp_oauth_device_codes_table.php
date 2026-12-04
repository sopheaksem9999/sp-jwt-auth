<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Sopheak\JwtAuth\Support\UserIdColumn;

// Device authorization grant (RFC 8628). Always created and left empty unless
// sp-jwt-auth.oauth_server.device.enabled is true. Only hashes are stored.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sp_oauth_device_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('client_id')->index('sp_oauth_device_codes_client_index');
            $table->string('device_public_id', 80)->unique('sp_oauth_device_codes_public_unique');
            $table->string('device_secret_hash', 128);
            $table->string('user_code_hash', 128)->index('sp_oauth_device_codes_user_code_index');
            $table->string('hash_key_id', 100)->nullable();
            $table->json('scopes');
            // pending | approved | denied
            $table->string('status', 20)->default('pending')->index('sp_oauth_device_codes_status_index');
            $table->string('user_type')->nullable();
            UserIdColumn::apply($table, nullable: true);
            $table->unsignedSmallInteger('interval_seconds')->default(5);
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expires_at')->index('sp_oauth_device_codes_expiry_index');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_oauth_device_codes');
    }
};
