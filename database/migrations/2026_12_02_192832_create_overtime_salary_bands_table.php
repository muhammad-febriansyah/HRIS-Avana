<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Tabel golongan gaji": a company that pays overtime as a flat rupiah per
 * hour chosen by the employee's basic wage (Rp3.200.000 earns Rp23.000 an
 * hour) instead of the statutory 1/173 × multiplier. Each row starts a band
 * at `min_basic`; a wage between two rows takes the lower one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_salary_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->decimal('min_basic', 15, 2);
            $table->decimal('hourly_rate', 15, 2);
            $table->timestamps();

            $table->unique(['tenant_id', 'min_basic']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_salary_bands');
    }
};
