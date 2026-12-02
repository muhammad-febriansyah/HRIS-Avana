<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A large payroll is computed by a queued job instead of inside the request.
 * While it runs the run is "calculating" and records how far it got, so the
 * payroll screen can show progress and refuse a second run; a job that dies
 * leaves the run "failed" with the reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->unsignedInteger('progress_total')->nullable()->after('status');
            $table->unsignedInteger('progress_done')->nullable()->after('progress_total');
            $table->timestamp('calculation_started_at')->nullable()->after('progress_done');
            $table->text('failure_message')->nullable()->after('calculation_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropColumn(['progress_total', 'progress_done', 'calculation_started_at', 'failure_message']);
        });
    }
};
