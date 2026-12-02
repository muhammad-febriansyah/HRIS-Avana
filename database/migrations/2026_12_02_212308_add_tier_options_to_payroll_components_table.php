<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Companies count a tiered allowance's days differently, so a Per Hari Tepat
 * Waktu component says how: whether a band's figure is paid per day or as one
 * sum for the month, whether a late day still counts, and whether a day needs
 * a rostered shift to count at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_components', function (Blueprint $table) {
            $table->string('tier_rate_mode')->default('per_day')->after('calc_basis');
            $table->boolean('tier_counts_late')->default(false)->after('tier_rate_mode');
            $table->boolean('tier_requires_shift')->default(true)->after('tier_counts_late');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_components', function (Blueprint $table) {
            $table->dropColumn(['tier_rate_mode', 'tier_counts_late', 'tier_requires_shift']);
        });
    }
};
