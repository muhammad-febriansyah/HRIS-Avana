<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Denda Alpa": a tenant's fine for Alpa days, read per payroll period from the
 * attendance the roster-driven marker wrote. Each row is a band of Alpa days in
 * the period ("3 hari ke atas") priced once for the period or per day, and
 * optionally narrowed to chosen employees through the pivot — no pivot rows
 * means the band applies to everyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_penalty_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('min_days');
            $table->unsignedSmallInteger('max_days')->nullable();
            $table->string('mode', 20)->default('per_day');
            $table->decimal('amount', 15, 2)->default(0);
            $table->boolean('replaces_proration')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('absence_penalty_rule_employee', function (Blueprint $table) {
            $table->id();
            $table->foreignId('absence_penalty_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();

            $table->unique(['absence_penalty_rule_id', 'employee_id'], 'absence_rule_employee_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absence_penalty_rule_employee');
        Schema::dropIfExists('absence_penalty_rules');
    }
};
