<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The optional Payroll PIN: a tenant switch, and each user's own PIN.
 *
 * Off by default — a tenant admin turns it on. The PIN is stored hashed, like
 * a password, and carries its own failed-attempt counter so a guessing run
 * freezes the PIN without locking the person out of the rest of the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->boolean('payroll_pin_enabled')->default(false);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('payroll_pin')->nullable();
            $table->timestamp('payroll_pin_set_at')->nullable();
            $table->unsignedTinyInteger('payroll_pin_failed_attempts')->default(0);
            $table->timestamp('payroll_pin_locked_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['payroll_pin', 'payroll_pin_set_at', 'payroll_pin_failed_attempts', 'payroll_pin_locked_until']);
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('payroll_pin_enabled');
        });
    }
};
