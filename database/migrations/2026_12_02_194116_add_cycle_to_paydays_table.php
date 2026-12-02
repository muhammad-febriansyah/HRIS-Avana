<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which payroll cycle a payday group is paid on. A company can pay its
 * office staff monthly and its field crew weekly: each payroll period then
 * pays only the employees whose group runs on its cycle, so nobody is paid
 * by both. Every existing group stays monthly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paydays', function (Blueprint $table) {
            $table->string('cycle')->default('monthly')->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('paydays', function (Blueprint $table) {
            $table->dropColumn('cycle');
        });
    }
};
