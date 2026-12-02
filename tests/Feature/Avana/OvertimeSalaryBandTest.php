<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\OvertimeRequest;
use App\Models\OvertimeSalaryBand;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\SalaryMaster;
use App\Models\Tenant;
use App\Models\User;
use App\Support\OvertimeRules;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

use function Pest\Laravel\actingAs;

/**
 * "Tabel golongan gaji": overtime paid as a flat rupiah per hour chosen by the
 * basic wage, the way the client's "Tarif Lembur" recap prices it.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    OvertimeRules::forget();

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->period = PayrollPeriod::forTenant($this->tenant->id)->orderByDesc('start_date')->firstOrFail();
    $this->employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();

    OvertimeRequest::forTenant($this->tenant->id)->where('employee_id', $this->employee->id)->delete();

    Route::middleware('web')->prefix('spec-band')->group(function (): void {
        Route::post('payroll/run', [PayrollController::class, 'run']);
    });

    foreach ([[3_000_000, 22_000], [3_200_000, 23_000], [3_500_000, 25_000]] as [$basic, $rate]) {
        OvertimeSalaryBand::factory()->create([
            'tenant_id' => $this->tenant->id,
            'min_basic' => $basic,
            'hourly_rate' => $rate,
        ]);
    }
});

/** Pay the employee this basic wage under a Master Gaji with this overtime method. */
function bandedEmployee(object $ctx, float $basic, string $method): void
{
    $component = PayrollComponent::forTenant($ctx->tenant->id)->where('code', 'BASIC')->firstOrFail();
    $component->update(['calc_basis' => 'fixed']);

    $master = giveMasterComponent($ctx->employee, $component, $basic);
    $master->update(['overtime_calc_method' => $method]);

    EmployeeSalaryComponent::where('employee_id', $ctx->employee->id)->delete();
}

/** An approved overtime record with the attendance that backs it. */
function bandedOvertime(object $ctx, float $hours, string $dayType = 'workday'): void
{
    $overtime = OvertimeRequest::create([
        'tenant_id' => $ctx->tenant->id,
        'employee_id' => $ctx->employee->id,
        'branch_id' => $ctx->employee->branch_id,
        'date' => $ctx->period->start_date->copy()->addDay()->toDateString(),
        'day_type' => $dayType,
        'hours' => $hours,
        'status' => 'approved',
    ]);

    seedOvertimeAttendance($overtime, $hours);
}

function bandedRunItem(object $ctx): PayrollRunItem
{
    actingAs($ctx->admin)->post('spec-band/payroll/run')->assertSessionHas('success');

    $run = PayrollRun::forTenant($ctx->tenant->id)->where('payroll_period_id', $ctx->period->id)->latest('id')->firstOrFail();

    return PayrollRunItem::where('payroll_run_id', $run->id)->where('employee_id', $ctx->employee->id)->firstOrFail();
}

/**
 * A workbook shaped like the client's recap: a guide sheet first, then the
 * rate table under a title, its wage written twice — in thousands as the
 * source had it, and in rupiah.
 *
 * @param  list<array{0: string, 1: int, 2: int, 3: int}>  $rows
 */
function bandWorkbook(array $rows, bool $withRupiahColumns = true): UploadedFile
{
    $book = new Spreadsheet;
    $book->getActiveSheet()->setTitle('Panduan')->fromArray([
        ['REKAP KETENTUAN UANG MAKAN, POTONGAN & LEMBUR'],
        ['Nominal gaji yang ditulis dalam ribuan dikonversi ke rupiah.'],
    ]);

    $sheet = $book->createSheet()->setTitle('Tarif Lembur');
    $sheet->fromArray([
        ['TARIF LEMBUR PER JAM'],
        ['Tarif lembur berdasarkan nominal gaji yang tercantum pada data sumber.'],
        [],
        $withRupiahColumns
            ? ['Gaji Pokok', 'Tarif Lembur / Jam', 'Gaji (Rupiah)', 'Tarif (Rupiah/Jam)']
            : ['Gaji Pokok', 'Tarif Lembur / Jam'],
    ]);
    $sheet->fromArray(array_map(
        fn (array $row): array => $withRupiahColumns ? $row : [$row[0], $row[1]],
        $rows,
    ), null, 'A5');

    $path = tempnam(sys_get_temp_dir(), 'band').'.xlsx';
    (new Xlsx($book))->save($path);

    return new UploadedFile($path, 'Rekap_Lembur.xlsx', null, null, true);
}

it('pays the flat rate of the band the basic wage falls in', function (): void {
    // 3.300.000 sits between the 3.200.000 and 3.500.000 rows: the lower one.
    bandedEmployee($this, 3_300_000, SalaryMaster::OVERTIME_SALARY_BAND);
    bandedOvertime($this, 3.0);

    $item = bandedRunItem($this);
    $snapshot = $item->calculation_snapshot['overtime'];
    $line = collect($item->calculation_snapshot['earnings'])->firstWhere('name', 'Lembur');

    expect((float) $line['amount'])->toBe(69_000.0)
        ->and($snapshot['method'])->toBe(SalaryMaster::OVERTIME_SALARY_BAND)
        ->and((float) $snapshot['band_min_basic'])->toBe(3_200_000.0)
        ->and((float) $snapshot['hourly_rate'])->toBe(23_000.0);
});

it('pays the same flat rate on a rest day, with no day multiplier', function (): void {
    bandedEmployee($this, 3_500_000, SalaryMaster::OVERTIME_SALARY_BAND);
    bandedOvertime($this, 2.0, 'rest_day');

    $line = collect(bandedRunItem($this)->calculation_snapshot['earnings'])->firstWhere('name', 'Lembur');

    expect((float) $line['amount'])->toBe(50_000.0);
});

it('falls back to the statutory rate for a wage below the first band', function (): void {
    bandedEmployee($this, 2_000_000, SalaryMaster::OVERTIME_SALARY_BAND);
    bandedOvertime($this, 1.0);

    $snapshot = bandedRunItem($this)->calculation_snapshot['overtime'];

    expect($snapshot)->not->toHaveKey('method')
        ->and((int) $snapshot['divisor'])->toBeGreaterThan(0);
});

it('leaves a Master Gaji on the regular method to the statutory rate', function (): void {
    bandedEmployee($this, 3_300_000, SalaryMaster::OVERTIME_REGULAR);
    bandedOvertime($this, 1.0);

    expect(bandedRunItem($this)->calculation_snapshot['overtime'])->not->toHaveKey('method');
});

it('imports the client recap, reading the rupiah columns', function (): void {
    actingAs($this->admin)
        ->post(route('avana.payroll.lembur.band.import'), [
            'file' => bandWorkbook([
                ['1.500', 10_000, 1_500_000, 10_000],
                ['2.700', 22_000, 2_700_000, 22_000],
                ['2.800', 22_000, 2_800_000, 22_000],
                ['7.000', 35_000, 7_000_000, 35_000],
            ]),
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect(OvertimeSalaryBand::forTenant($this->tenant->id)->orderBy('min_basic')->get()
        ->map(fn (OvertimeSalaryBand $band): array => [(float) $band->min_basic, (float) $band->hourly_rate])
        ->all())->toBe([
            [1_500_000.0, 10_000.0],
            [2_700_000.0, 22_000.0],
            [2_800_000.0, 22_000.0],
            [7_000_000.0, 35_000.0],
        ]);
});

it('refuses a table written in thousands and keeps the existing one', function (): void {
    actingAs($this->admin)
        ->post(route('avana.payroll.lembur.band.import'), [
            'file' => bandWorkbook([['3.000', 22_000, 0, 0]], withRupiahColumns: false),
        ])
        ->assertSessionHasErrors('file');

    expect(OvertimeSalaryBand::forTenant($this->tenant->id)->count())->toBe(3);
});

it('re-prices an existing band and refuses a wage written in thousands', function (): void {
    actingAs($this->admin)
        ->post(route('avana.payroll.lembur.band.store'), ['min_basic' => 3_200_000, 'hourly_rate' => 24_000])
        ->assertSessionHas('success');

    actingAs($this->admin)
        ->post(route('avana.payroll.lembur.band.store'), ['min_basic' => 3_200, 'hourly_rate' => 24_000])
        ->assertSessionHasErrors('min_basic');

    expect(OvertimeSalaryBand::forTenant($this->tenant->id)->count())->toBe(3)
        ->and((float) OvertimeSalaryBand::forTenant($this->tenant->id)->where('min_basic', 3_200_000)->value('hourly_rate'))->toBe(24_000.0);
});
