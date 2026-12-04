<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Sopheak\JwtAuth\Support\UserIdColumn;

// Always created (like the other optional modules) and left empty unless
// sp-jwt-auth.mfa.totp.enabled is true.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sp_jwt_totp_factors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('user_type');
            UserIdColumn::apply($table);
            // The base32 secret, encrypted with its own key (mfa.totp.encryption_key).
            $table->text('secret_encrypted');
            $table->timestamp('confirmed_at')->nullable();
            // The time step of the last accepted code: a step is never accepted twice.
            $table->unsignedBigInteger('last_used_step')->nullable();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();

            // One factor per user.
            $table->unique(['user_type', 'user_id'], 'sp_jwt_totp_factors_user_unique');
        });

        Schema::create('sp_jwt_totp_recovery_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('factor_id')->index('sp_jwt_totp_recovery_codes_factor_index');
            $table->string('code_hash', 128);
            $table->string('hash_key_id', 100)->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->foreign('factor_id')->references('id')->on('sp_jwt_totp_factors')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_jwt_totp_recovery_codes');
        Schema::dropIfExists('sp_jwt_totp_factors');
    }
};
