<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\Employee;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->period = PayrollPeriod::forTenant($this->tenant->id)->orderByDesc('start_date')->firstOrFail();
    $this->employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();

    $basic = PayrollComponent::forTenant($this->tenant->id)->where('code', 'BASIC')->firstOrFail();
    $basic->update(['calc_basis' => 'fixed']);
    giveMasterComponent($this->employee, $basic, 7_000_000);

    Route::middleware('web')->prefix('spec-export')->group(function (): void {
        Route::post('payroll/run', [PayrollController::class, 'run']);
        Route::get('payroll/payslip/{item}/pdf', [PayrollController::class, 'payslipPdf']);
        Route::get('payroll/transfer', [PayrollController::class, 'transferFile']);
        Route::get('payroll/bpjs', [PayrollController::class, 'bpjsFile']);
        Route::get('payroll/1721/{employee}', [PayrollController::class, 'taxForm1721']);
    });

    actingAs($this->admin)->post('spec-export/payroll/run')->assertSessionHas('success');
    $this->run = PayrollRun::forTenant($this->tenant->id)->where('payroll_period_id', $this->period->id)->latest('id')->firstOrFail();
    // Bank/BPJS export requires a finalized (locked) run.
    $this->run->update(['status' => 'locked']);
});

it('streams a payslip PDF', function (): void {
    $item = PayrollRunItem::where('payroll_run_id', $this->run->id)->where('employee_id', $this->employee->id)->firstOrFail();

    $response = actingAs($this->admin)->get("spec-export/payroll/payslip/{$item->public_id}/pdf");

    $response->assertOk();
    $response->assertHeader('content-type', 'application/pdf');
    expect(substr($response->getContent(), 0, 4))->toBe('%PDF');
});

it('exports a BCA-format bank transfer file', function (): void {
    $response = actingAs($this->admin)->get('spec-export/payroll/transfer?bank=bca');

    $response->assertOk();
    expect($response->streamedContent())->toContain('No Rekening Tujuan');
});

it('falls back to the generic layout for an unknown bank', function (): void {
    Excel::fake();
    Excel::matchByRegex();

    actingAs($this->admin)->get('spec-export/payroll/transfer?bank=nonsense')->assertOk();

    Excel::assertDownloaded('/^daftar-transfer-/');
});

it('exports the BPJS contribution report', function (): void {
    $response = actingAs($this->admin)->get('spec-export/payroll/bpjs');

    $response->assertOk();
    expect($response->streamedContent())->toContain('JHT (Karyawan)');
});

it('generates an annual 1721-A1 tax slip PDF', function (): void {
    $year = $this->period->start_date->year;

    // Employees are addressed by their opaque route key, not the id.
    $response = actingAs($this->admin)->get("spec-export/payroll/1721/{$this->employee->getRouteKey()}?year={$year}");

    $response->assertOk();
    $response->assertHeader('content-type', 'application/pdf');
    expect(substr($response->getContent(), 0, 4))->toBe('%PDF');
});

it('exports BPJS for the locked period on screen while a newer month is only calculated', function (): void {
    // The next month has been run but not locked yet.
    $next = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'NEXT-SPEC',
        'name' => 'Bulan berikutnya',
        'cycle' => 'monthly',
        'start_date' => $this->period->end_date->copy()->addDay()->toDateString(),
        'end_date' => $this->period->end_date->copy()->addDay()->endOfMonth()->toDateString(),
        'status' => 'draft',
    ]);
    actingAs($this->admin)->post('spec-export/payroll/run', ['payroll_period_id' => $next->id])->assertSessionHas('success');

    // The newest run is not locked, so the old resolver refused every export.
    actingAs($this->admin)->get('spec-export/payroll/bpjs')->assertSessionHasErrors('payroll');

    $response = actingAs($this->admin)->get('spec-export/payroll/bpjs?payroll_period_id='.$this->period->id);

    $response->assertOk();
    expect($response->streamedContent())->toContain('JHT (Karyawan)');

    $transfer = actingAs($this->admin)->get('spec-export/payroll/transfer?bank=bca&payroll_period_id='.$this->period->id);

    $transfer->assertOk();
    expect($transfer->streamedContent())->toContain('No Rekening Tujuan');
});
