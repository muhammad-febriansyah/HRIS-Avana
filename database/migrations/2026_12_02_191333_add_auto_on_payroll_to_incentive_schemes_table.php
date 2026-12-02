<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A rule-based incentive (a meal allowance tiered by on-time days) can be
 * worked out by the payroll run itself instead of waiting on HR to press
 * "Hitung" and an approver to sign every row: the payroll run's own approval
 * is the sign-off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incentive_schemes', function (Blueprint $table) {
            $table->boolean('auto_on_payroll')->default(false)->after('prorate_partial_period');
        });
    }

    public function down(): void
    {
        Schema::table('incentive_schemes', function (Blueprint $table) {
            $table->dropColumn('auto_on_payroll');
        });
    }
};
