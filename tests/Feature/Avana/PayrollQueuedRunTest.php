<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Jobs\RunPayrollJob;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/**
 * A large payroll is computed by a queued job: the run is "calculating" with
 * progress until the job finishes, nothing may approve or re-run it meanwhile,
 * and a job that dies leaves it "failed" with the reason.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->period = PayrollPeriod::forTenant($this->tenant->id)->where('status', 'draft')->orderByDesc('start_date')->firstOrFail();

    Route::middleware('web')->prefix('spec-queued')->group(function (): void {
        Route::get('payroll', [PayrollController::class, 'index']);
        Route::post('payroll/run', [PayrollController::class, 'run']);
        Route::post('payroll/approve', [PayrollController::class, 'approve']);
        Route::post('payroll/recalculate', [PayrollController::class, 'recalculate']);
    });

    // Every run of this demo tenant goes to the queue.
    config(['payroll.queue_threshold' => 0]);
});

function queuedRun(object $ctx): PayrollRun
{
    return PayrollRun::forTenant($ctx->tenant->id)
        ->where('payroll_period_id', $ctx->period->id)
        ->current()
        ->latest('id')
        ->firstOrFail();
}

it('hands a payroll above the threshold to a queued job and marks the run calculating', function (): void {
    Queue::fake();

    actingAs($this->admin)
        ->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id])
        ->assertSessionHas('success');

    $run = queuedRun($this);

    Queue::assertPushed(RunPayrollJob::class, fn (RunPayrollJob $job): bool => $job->payrollRunId === $run->id
        && count($job->employeeIds) === $run->progress_total);

    expect($run->status)->toBe(PayrollRun::STATUS_CALCULATING)
        ->and($run->progress_total)->toBeGreaterThan(0)
        ->and($run->progress_done)->toBe(0)
        ->and(PayrollRunItem::where('payroll_run_id', $run->id)->count())->toBe(0);
});

it('finishes the run when the job is worked', function (): void {
    actingAs($this->admin)
        ->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id])
        ->assertSessionHas('success');

    $run = queuedRun($this);

    expect($run->status)->toBe(PayrollRun::STATUS_CALCULATED)
        ->and($run->progress_done)->toBe($run->progress_total)
        ->and($run->employee_count)->toBe($run->progress_total)
        ->and(PayrollRunItem::where('payroll_run_id', $run->id)->count())->toBe($run->progress_total);
});

it('refuses to re-run, recalculate or approve while the job is still calculating', function (): void {
    Queue::fake();

    actingAs($this->admin)->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id]);
    $employeeId = $this->tenant->employees()->value('id');

    actingAs($this->admin)
        ->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id])
        ->assertSessionHasErrors('payroll');

    actingAs($this->admin)
        ->post('spec-queued/payroll/recalculate', ['payroll_period_id' => $this->period->id, 'employee_ids' => [$employeeId]])
        ->assertSessionHasErrors('payroll');

    actingAs($this->admin)
        ->post('spec-queued/payroll/approve', ['payroll_period_id' => $this->period->id])
        ->assertSessionHasErrors('payroll');

    Queue::assertPushed(RunPayrollJob::class, 1);
});

it('lets a run abandoned by a dead worker be started again', function (): void {
    Queue::fake();

    actingAs($this->admin)->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id]);
    queuedRun($this)->update(['calculation_started_at' => now()->subHours(2)]);

    actingAs($this->admin)
        ->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    Queue::assertPushed(RunPayrollJob::class, 2);
});

it('marks the run failed with the reason when the job dies, and shows it', function (): void {
    Queue::fake();

    actingAs($this->admin)->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id]);
    $run = queuedRun($this);

    (new RunPayrollJob($run->id, [], (int) $this->admin->id))->failed(new RuntimeException('Worker kehabisan memori'));

    expect($run->refresh()->status)->toBe(PayrollRun::STATUS_FAILED)
        ->and($run->failure_message)->toBe('Worker kehabisan memori');

    actingAs($this->admin)
        ->get('spec-queued/payroll?period='.$this->period->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('calculation.status', 'failed')
            ->where('calculation.failure_message', 'Worker kehabisan memori')
            ->etc());
});

it('ignores a job whose run was re-run or given up on before it started', function (): void {
    Queue::fake();

    actingAs($this->admin)->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id]);
    $run = queuedRun($this);
    $run->update(['status' => PayrollRun::STATUS_FAILED]);

    app()->call([new RunPayrollJob($run->id, [1], (int) $this->admin->id), 'handle']);

    expect($run->refresh()->status)->toBe(PayrollRun::STATUS_FAILED)
        ->and(PayrollRunItem::where('payroll_run_id', $run->id)->count())->toBe(0);
});

it('keeps a payroll under the threshold synchronous', function (): void {
    config(['payroll.queue_threshold' => 100_000]);
    Queue::fake();

    actingAs($this->admin)
        ->post('spec-queued/payroll/run', ['payroll_period_id' => $this->period->id])
        ->assertSessionHas('success', 'Payroll dihitung');

    Queue::assertNothingPushed();
    expect(queuedRun($this)->status)->toBe(PayrollRun::STATUS_CALCULATED);
});
