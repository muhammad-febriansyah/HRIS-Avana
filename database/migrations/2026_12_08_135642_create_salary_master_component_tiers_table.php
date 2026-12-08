<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The rate table of a "Per Hari Tepat Waktu" component moves from the
 * component itself to each Master Gaji it is checked into: every salary
 * template prices the bands itself (1–10 hari Rp10.000, 11–15 Rp12.000…),
 * so a component defines the counting rules while Master Gaji holds the
 * rupiah — the same split a plain nominal already follows.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Recover cleanly if a previous MySQL attempt created the table before
        // failing on the auto-generated unique index name length.
        if (Schema::hasTable('salary_master_component_tiers') && Schema::hasTable('payroll_component_tiers')) {
            Schema::drop('salary_master_component_tiers');
        }

        Schema::create('salary_master_component_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('salary_master_component_id')
                ->constrained(indexName: 'sm_component_tiers_component_fk')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('min_days');
            $table->unsignedSmallInteger('max_days')->nullable();
            $table->decimal('amount', 15, 2);
            $table->timestamps();

            $table->unique(['salary_master_component_id', 'min_days'], 'sm_component_tiers_component_min_days_unique');
        });

        // Carry every existing band onto each Master Gaji that already pays
        // the component, so a live client's meal allowance survives the move.
        if (Schema::hasTable('payroll_component_tiers')) {
            $rows = DB::table('payroll_component_tiers')
                ->join('salary_master_components', 'salary_master_components.payroll_component_id', '=', 'payroll_component_tiers.payroll_component_id')
                ->where('salary_master_components.included', true)
                ->select(
                    'salary_master_components.id as salary_master_component_id',
                    'payroll_component_tiers.tenant_id',
                    'payroll_component_tiers.min_days',
                    'payroll_component_tiers.max_days',
                    'payroll_component_tiers.amount',
                )
                ->get();

            foreach ($rows as $row) {
                DB::table('salary_master_component_tiers')->insert([
                    'salary_master_component_id' => $row->salary_master_component_id,
                    'tenant_id' => $row->tenant_id,
                    'min_days' => $row->min_days,
                    'max_days' => $row->max_days,
                    'amount' => $row->amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            Schema::dropIfExists('payroll_component_tiers');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_master_component_tiers');
    }
};
