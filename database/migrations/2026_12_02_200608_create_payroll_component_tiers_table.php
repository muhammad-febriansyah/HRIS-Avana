<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rate table of a "Per Hari Tepat Waktu" component: an allowance paid
 * per on-time day at a rate chosen by how many on-time days the employee
 * reached in the period (1–10 days at Rp30.000 a day, 11–15 at Rp35.000…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_component_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_component_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('min_days');
            $table->unsignedSmallInteger('max_days')->nullable();
            $table->decimal('amount', 15, 2);
            $table->timestamps();

            $table->unique(['payroll_component_id', 'min_days']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_component_tiers');
    }
};
