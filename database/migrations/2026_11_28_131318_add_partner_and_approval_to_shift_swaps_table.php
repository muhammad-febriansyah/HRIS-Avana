<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A shift swap now asks the colleague first and only then goes to approval.
 *
 * - `employee_id` mirrors `requester_id`. Every other approvable request names
 *   its requester `employee_id`, and the approval engine, MSS queue, approval
 *   centre and notifier all read that column, so the swap carries it too
 *   rather than each of them learning a special case. The model keeps it in
 *   step with `requester_id` on save.
 * - `current_approver_id` holds an EMPLOYEE id, like the other request tables
 *   (the MSS queue matches it against the manager's employee id), so it has
 *   no foreign key to users.
 * - `partner_responded_at` stamps the colleague's answer; `decided_by` /
 *   `decided_at` / `rejection_reason` record the approver's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_swaps', function (Blueprint $table): void {
            $table->unsignedBigInteger('employee_id')->nullable()->after('requester_id');
            $table->unsignedBigInteger('current_approver_id')->nullable()->after('status');
            $table->timestamp('partner_responded_at')->nullable()->after('current_approver_id');
            $table->foreignId('decided_by')->nullable()->after('partner_responded_at')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
            $table->text('rejection_reason')->nullable()->after('decided_at');

            $table->index(['tenant_id', 'employee_id']);
            $table->index(['tenant_id', 'current_approver_id']);
        });

        DB::table('shift_swaps')->update(['employee_id' => DB::raw('requester_id')]);

        // Swaps already waiting were filed before anyone's manager could see
        // them; point them at the requester's manager so they reach a queue.
        DB::table('shift_swaps')
            ->where('status', 'pending')
            ->update([
                'current_approver_id' => DB::raw('(SELECT manager_id FROM employees WHERE employees.id = shift_swaps.requester_id)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('shift_swaps', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'employee_id']);
            $table->dropIndex(['tenant_id', 'current_approver_id']);
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['employee_id', 'current_approver_id', 'partner_responded_at', 'decided_at', 'rejection_reason']);
        });
    }
};
