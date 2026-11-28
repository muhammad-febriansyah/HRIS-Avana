<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A phone's permission to sign its owner in with a fingerprint.
 *
 * The phone keeps a random secret behind the OS biometric prompt; only its
 * SHA-256 lands here, so a database leak hands out nothing usable. The row
 * remembers the account's `token_version` at enrolment: changing the password
 * or signing out every device bumps it and retires the credential with the
 * sessions. One row per account per phone; a shared phone can hold several.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id');
            $table->string('secret_hash', 64);
            $table->unsignedInteger('token_version')->default(0);
            $table->string('device_name')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_credentials');
    }
};
