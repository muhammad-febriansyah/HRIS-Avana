<?php

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Loan;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->hrAdmin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenantId = (int) $this->hrAdmin->tenant_id;

    // A calculated run to operate on.
    actingAs($this->hrAdmin)->post(route('avana.payroll.run'))->assertSessionHas('success');
    $this->run = PayrollRun::forTenant($this->tenantId)->latest('id')->firstOrFail();
});

it('records who ran the payroll', function (): void {
    expect((int) $this->run->run_by)->toBe($this->hrAdmin->id);
    expect($this->run->status)->toBe('calculated');
});

it('updates the period pay date supplied from the run confirmation', function (): void {
    $period = PayrollPeriod::find($this->run->payroll_period_id);

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.run'), ['pay_date' => '2026-06-27'])
        ->assertSessionHas('success');

    expect($period->fresh()->pay_date->toDateString())->toBe('2026-06-27');
});

it('blocks bank transfer & BPJS export until the period is locked', function (): void {
    actingAs($this->hrAdmin)
        ->get(route('avana.payroll.transfer'))
        ->assertSessionHasErrors('payroll');

    actingAs($this->hrAdmin)
        ->get(route('avana.payroll.bpjs.export'))
        ->assertSessionHasErrors('payroll');
});

it('allows bank transfer once the run is locked', function (): void {
    actingAs($this->hrAdmin)->post(route('avana.payroll.approve'))->assertSessionHas('success');
    actingAs($this->hrAdmin)->post(route('avana.payroll.lock'))->assertSessionHas('success');

    actingAs($this->hrAdmin)
        ->get(route('avana.payroll.transfer'))
        ->assertOk();
});

it('lets the runner self-approve when segregation is off (default)', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.approve'))
        ->assertSessionHas('success');

    expect($this->run->fresh()->status)->toBe('approved');
});

it('stores the approval keterangan on the run', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.approve'), ['note' => 'Sudah dicek, sesuai'])
        ->assertSessionHas('success');

    expect($this->run->fresh()->approval_note)->toBe('Sudah dicek, sesuai');
});

it('rejects a run back to calculated with a reason', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.reject'), ['note' => 'Ada komponen keliru'])
        ->assertSessionHas('success');

    $run = $this->run->fresh();
    expect($run->status)->toBe('calculated');
    expect($run->rejection_note)->toBe('Ada komponen keliru');
    expect((int) $run->rejected_by)->toBe($this->hrAdmin->id);
    expect($run->approved_by)->toBeNull();
});

it('requires a reason to reject', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.reject'))
        ->assertSessionHasErrors('note');
});

it('clears a rejection when the run is recomputed', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.reject'), ['note' => 'Perbaiki dulu'])
        ->assertSessionHas('success');
    expect($this->run->fresh()->rejection_note)->toBe('Perbaiki dulu');

    actingAs($this->hrAdmin)->post(route('avana.payroll.run'))->assertSessionHas('success');

    expect($this->run->fresh()->rejection_note)->toBeNull();
});

it('blocks locking a rejected run until it is re-approved', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.reject'), ['note' => 'Belum benar'])
        ->assertSessionHas('success');

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.lock'))
        ->assertSessionHasErrors('payroll');

    expect($this->run->fresh()->status)->toBe('calculated');
});

it('blocks the runner from approving their own run when segregation is on', function (): void {
    $this->hrAdmin->tenant->update(['enforce_payroll_segregation' => true]);

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.approve'))
        ->assertSessionHasErrors('payroll');

    expect($this->run->fresh()->status)->toBe('calculated');
});

it('allows approval by a user who did not run it when segregation is on', function (): void {
    $this->hrAdmin->tenant->update(['enforce_payroll_segregation' => true]);
    // Someone else ran it.
    $other = User::where('tenant_id', $this->tenantId)
        ->where('id', '!=', $this->hrAdmin->id)
        ->firstOrFail();
    $this->run->update(['run_by' => $other->id]);

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.approve'))
        ->assertSessionHas('success');

    expect($this->run->fresh()->status)->toBe('approved');
});

it('reopens a locked period back to draft with an authorized reason', function (): void {
    actingAs($this->hrAdmin)->post(route('avana.payroll.approve'))->assertSessionHas('success');
    actingAs($this->hrAdmin)->post(route('avana.payroll.lock'))->assertSessionHas('success');

    $periodId = $this->run->fresh()->payroll_period_id;
    expect(PayrollPeriod::find($periodId)->status)->toBe('locked');

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.unlock'), ['payroll_period_id' => $periodId, 'reason' => 'Koreksi komponen keliru'])
        ->assertSessionHas('success');

    expect(PayrollPeriod::find($periodId)->status)->toBe('draft');
    // The finalised run is kept exactly as it was paid and closed off; the next
    // calculation opens a new revision rather than overwriting it.
    expect($this->run->fresh()->status)->toBe('locked');
    expect($this->run->fresh()->superseded_at)->not->toBeNull();
});

it('requires a reason to unlock', function (): void {
    actingAs($this->hrAdmin)->post(route('avana.payroll.approve'))->assertSessionHas('success');
    actingAs($this->hrAdmin)->post(route('avana.payroll.lock'))->assertSessionHas('success');

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.unlock'), ['payroll_period_id' => $this->run->fresh()->payroll_period_id])
        ->assertSessionHasErrors('reason');
});

it('refuses to unlock a period that is not locked', function (): void {
    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.unlock'), ['payroll_period_id' => $this->run->payroll_period_id, 'reason' => 'Belum dikunci'])
        ->assertSessionHasErrors('payroll');
});

it('records the unlock on the audit trail', function (): void {
    actingAs($this->hrAdmin)->post(route('avana.payroll.approve'))->assertSessionHas('success');
    actingAs($this->hrAdmin)->post(route('avana.payroll.lock'))->assertSessionHas('success');

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.unlock'), ['payroll_period_id' => $this->run->fresh()->payroll_period_id, 'reason' => 'Salah tanggal bayar'])
        ->assertSessionHas('success');

    $log = AuditLog::where('tenant_id', $this->tenantId)->where('action', 'payroll_unlocked')->latest('id')->first();

    expect($log)->not->toBeNull();
    expect($log->new_values['reason'] ?? null)->toBe('Salah tanggal bayar');
    expect((int) $log->user_id)->toBe($this->hrAdmin->id);
});

it('disburses a THR period through approve, lock and transfer by period id', function (): void {
    actingAs($this->hrAdmin)->post(route('avana.payroll.thr'))->assertSessionHas('success');

    $thr = PayrollPeriod::forTenant($this->tenantId)->where('code', 'like', 'THR-%')->firstOrFail();
    $thrRun = PayrollRun::forTenant($this->tenantId)->where('payroll_period_id', $thr->id)->firstOrFail();

    expect($thrRun->status)->toBe('calculated');
    expect((int) $thrRun->run_by)->toBe($this->hrAdmin->id);

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.approve'), ['payroll_period_id' => $thr->id])
        ->assertSessionHas('success');
    expect($thrRun->fresh()->status)->toBe('approved');

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.lock'), ['payroll_period_id' => $thr->id])
        ->assertSessionHas('success');
    expect($thrRun->fresh()->status)->toBe('locked');

    // The default (generic) layout is the sheet finance reads and forwards, so
    // it goes out as a workbook with the company's letterhead.
    $response = actingAs($this->hrAdmin)
        ->get(route('avana.payroll.transfer', ['payroll_period_id' => $thr->id]));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))
        ->toContain('spreadsheetml.sheet');

    // A per-bank layout stays bare CSV: an upload form rejects a letterhead.
    $csv = actingAs($this->hrAdmin)
        ->get(route('avana.payroll.transfer', ['payroll_period_id' => $thr->id, 'bank' => 'bca']));

    $csv->assertOk();
    expect($csv->headers->get('Content-Type'))->toContain('text/csv');
});

it('still targets the regular period when no period id is given', function (): void {
    // A THR period exists but the default approve targets the regular run.
    actingAs($this->hrAdmin)->post(route('avana.payroll.thr'))->assertSessionHas('success');

    actingAs($this->hrAdmin)->post(route('avana.payroll.approve'))->assertSessionHas('success');

    expect($this->run->fresh()->status)->toBe('approved');
});

it('reverses a loan installment advance when unlocking', function (): void {
    $employee = Employee::forTenant($this->tenantId)->where('status', 'active')->orderBy('id')->firstOrFail();

    $loan = Loan::create([
        'tenant_id' => $this->tenantId,
        'employee_id' => $employee->id,
        'amount' => 3_000_000,
        'tenor_months' => 6,
        'interest_rate' => 0,
        'monthly_installment' => 500_000,
        'paid_installments' => 0,
        'purpose' => 'Uji unlock',
        'status' => 'approved',
    ]);

    // Paid enough this month for the instalment to come off.
    $basic = PayrollComponent::forTenant($this->tenantId)->where('code', 'BASIC')->firstOrFail();
    $basic->update(['calc_basis' => 'fixed']);
    giveMasterComponent($employee, $basic, 5_000_000);

    // Recompute so the new loan is picked up into the run snapshot, then finalize.
    actingAs($this->hrAdmin)->post(route('avana.payroll.run'))->assertSessionHas('success');
    actingAs($this->hrAdmin)->post(route('avana.payroll.approve'))->assertSessionHas('success');
    actingAs($this->hrAdmin)->post(route('avana.payroll.lock'))->assertSessionHas('success');

    expect((int) $loan->fresh()->paid_installments)->toBe(1);

    actingAs($this->hrAdmin)
        ->post(route('avana.payroll.unlock'), ['payroll_period_id' => $this->run->fresh()->payroll_period_id, 'reason' => 'Reversal cicilan'])
        ->assertSessionHas('success');

    expect((int) $loan->fresh()->paid_installments)->toBe(0);
    expect($loan->fresh()->status)->toBe('approved');
});
