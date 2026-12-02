<?php

namespace App\Jobs;

use App\Http\Controllers\Avana\PayrollController;
use App\Models\PayrollRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Computes a large payroll run off the request cycle.
 *
 * The run controller has already prepared the run (status "calculating",
 * the employees it pays, their PTKP checked) inside its own transaction;
 * this job only works the employees through the salary engine, in chunks
 * that each commit, recording progress as it goes. A run that is no longer
 * calculating when the job starts — re-run, imported over, given up on — is
 * left alone.
 */
class RunPayrollJob implements ShouldQueue
{
    use Queueable;

    /** A payroll is money: a half-finished retry is worse than a clear failure. */
    public int $tries = 1;

    /**
     * Kept under the database queue's retry_after (960s): a job still running
     * when that passes is handed to another worker, which with one try would
     * fail it — and mark a run failed that is still being computed.
     */
    public int $timeout = 900;

    /**
     * @param  list<int>  $employeeIds
     */
    public function __construct(
        public int $payrollRunId,
        public array $employeeIds,
        public int $actorId,
    ) {}

    public function handle(PayrollController $engine): void
    {
        $run = PayrollRun::with('period')->find($this->payrollRunId);

        if ($run === null || $run->status !== PayrollRun::STATUS_CALCULATING || $run->period === null) {
            return;
        }

        $engine->computeRun($run, $run->period, $this->employeeIds, $this->actorId);
    }

    /**
     * Leave the run in a state the payroll screen can explain, instead of
     * calculating forever.
     */
    public function failed(?Throwable $exception): void
    {
        PayrollRun::whereKey($this->payrollRunId)
            ->where('status', PayrollRun::STATUS_CALCULATING)
            ->update([
                'status' => PayrollRun::STATUS_FAILED,
                'failure_message' => mb_substr($exception?->getMessage() ?? 'Proses dihentikan.', 0, 1000),
            ]);
    }
}
