<?php

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenantId = (int) $this->admin->tenant_id;

    ShiftSchedule::forTenant($this->tenantId)->delete();

    [$this->first, $this->second] = Employee::forTenant($this->tenantId)
        ->where('status', 'active')
        ->whereNotNull('employee_number')
        ->orderBy('id')
        ->take(2)
        ->get()
        ->all();

    $this->morning = rosterShift($this->tenantId, 'XPG', 'Uji Pagi', '07:00', '15:00');
    $this->night = rosterShift($this->tenantId, 'XMLM', 'Uji Malam', '23:00', '07:00');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function rosterShift(int $tenantId, ?string $code, string $name, string $start, string $end, array $overrides = []): Shift
{
    return Shift::create([
        'tenant_id' => $tenantId,
        'code' => $code,
        'name' => $name,
        'start_time' => $start,
        'end_time' => $end,
        'status' => 'active',
        ...$overrides,
    ]);
}

/**
 * @param  array<int, array<int, string|int>>  $rows
 */
function rosterFile(array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'roster').'.xlsx';

    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    return new UploadedFile($path, 'jadwal.xlsx', null, null, true);
}

/**
 * @param  array<int, array<int, string|int>>  $rows
 */
function uploadRoster(array $rows): TestResponse
{
    return actingAs(test()->admin)
        ->from(route('avana.roster'))
        ->post(route('avana.roster.import'), ['file' => rosterFile($rows)]);
}

function rosterRow(Employee $employee, string $date): ?ShiftSchedule
{
    return ShiftSchedule::where('employee_id', $employee->id)->whereDate('date', $date)->first();
}

it('downloads a template holding the roster as it stands', function (): void {
    ShiftSchedule::create(['tenant_id' => $this->tenantId, 'employee_id' => $this->first->id, 'shift_id' => $this->morning->id, 'date' => '2026-12-07']);
    ShiftSchedule::create(['tenant_id' => $this->tenantId, 'employee_id' => $this->first->id, 'shift_id' => null, 'date' => '2026-12-08']);

    $response = actingAs($this->admin)
        ->get(route('avana.roster.template', ['start_date' => '2026-12-07', 'end_date' => '2026-12-09']))
        ->assertOk()
        ->assertDownload('jadwal-absensi-2026-12-07-sd-2026-12-09.xlsx');

    $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
    $rows = $book->getSheetByName('Jadwal')->toArray();
    $row = collect($rows)->firstWhere(0, $this->first->employee_number);

    expect($book->getSheetNames())->toBe(['Jadwal', 'Daftar Shift', 'Petunjuk'])
        ->and($rows[0])->toBe(['nomor_karyawan', 'nama', '2026-12-07 Sen', '2026-12-08 Sel', '2026-12-09 Rab'])
        ->and($row[2])->toBe('XPG')
        ->and($row[3])->toBe('OFF')
        ->and((string) $row[4])->toBe('')
        ->and(array_column($book->getSheetByName('Daftar Shift')->toArray(), 0))->toContain('XPG', 'XMLM', 'OFF');
});

it('writes nothing when the template is uploaded untouched', function (): void {
    ShiftSchedule::create(['tenant_id' => $this->tenantId, 'employee_id' => $this->first->id, 'shift_id' => $this->morning->id, 'date' => '2026-12-07']);

    $template = actingAs($this->admin)
        ->get(route('avana.roster.template', ['start_date' => '2026-12-07', 'end_date' => '2026-12-09']))
        ->baseResponse->getFile()->getPathname();

    $before = ShiftSchedule::orderBy('id')->get()->toArray();

    actingAs($this->admin)
        ->post(route('avana.roster.import'), ['file' => new UploadedFile($template, 'jadwal.xlsx', null, null, true)])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Tidak ada perubahan: semua jadwal di berkas sudah sama.');

    expect(ShiftSchedule::orderBy('id')->get()->toArray())->toBe($before);
});

it('creates, replaces and marks days off, leaving blank cells alone', function (): void {
    foreach (['2026-12-07', '2026-12-08', '2026-12-09'] as $date) {
        ShiftSchedule::create(['tenant_id' => $this->tenantId, 'employee_id' => $this->first->id, 'shift_id' => $this->morning->id, 'date' => $date]);
    }

    uploadRoster([
        ['nomor_karyawan', 'nama', '2026-12-07 Sen', '2026-12-08 Sel', '2026-12-09 Rab'],
        [$this->first->employee_number, '', 'XMLM', 'libur', ''],
        [$this->second->employee_number, '', 'uji  pagi', '', 'OFF'],
    ])->assertSessionHasNoErrors()->assertSessionHas('success', '4 jadwal untuk 2 karyawan disimpan dari berkas.');

    expect(rosterRow($this->first, '2026-12-07')->shift_id)->toBe($this->night->id)
        ->and(rosterRow($this->first, '2026-12-08')->shift_id)->toBeNull()
        ->and(rosterRow($this->first, '2026-12-09')->shift_id)->toBe($this->morning->id)
        ->and(rosterRow($this->second, '2026-12-07')->shift_id)->toBe($this->morning->id)
        ->and(rosterRow($this->second, '2026-12-08'))->toBeNull()
        ->and(rosterRow($this->second, '2026-12-09'))->not->toBeNull()
        ->and(rosterRow($this->second, '2026-12-09')->shift_id)->toBeNull()
        ->and(ShiftSchedule::forTenant($this->tenantId)->count())->toBe(5);
});

it('reads the date formats Excel leaves behind', function (string|int $header): void {
    uploadRoster([
        ['nomor_karyawan', 'nama', $header],
        [$this->first->employee_number, '', 'XPG'],
    ])->assertSessionHasNoErrors();

    expect(rosterRow($this->first, '2026-12-07')?->shift_id)->toBe($this->morning->id);
})->with([
    'template' => '2026-12-07 Sen',
    'iso' => '2026-12-07',
    'day first' => '07/12/2026',
    'serial number' => 46363,
]);

it('rejects the whole file when one cell is wrong', function (string $cell, string $message): void {
    rosterShift($this->tenantId, 'XKRJ', 'Uji Hari Kerja', '08:00', '17:00', ['work_days' => [1, 2, 3, 4, 5]]);
    rosterShift($this->tenantId, 'XMATI', 'Uji Nonaktif', '08:00', '17:00', ['status' => 'inactive']);
    rosterShift($this->tenantId, 'XA', 'Uji Kembar', '08:00', '17:00');
    rosterShift($this->tenantId, 'XB', 'Uji Kembar', '09:00', '18:00');

    // 2026-12-12 is a Saturday.
    uploadRoster([
        ['nomor_karyawan', 'nama', '2026-12-07', '2026-12-12'],
        [$this->first->employee_number, '', 'XPG', 'XPG'],
        [$this->second->employee_number, '', 'XPG', $cell],
    ])->assertSessionHasErrors(['file' => $message]);

    expect(ShiftSchedule::forTenant($this->tenantId)->count())->toBe(0);
})->with([
    'unknown shift' => ['SALAH', 'Sel D3: shift "SALAH" tidak dikenal.'],
    'inactive shift' => ['XMATI', 'Sel D3: shift "XMATI" tidak dikenal.'],
    'shared name' => ['Uji Kembar', 'Sel D3: "Uji Kembar" dipakai lebih dari satu shift, tulis yang lain (kode atau nama).'],
    'day it does not run' => ['XKRJ', 'Sel D3: Uji Hari Kerja hanya berjalan pada hari Senin, Selasa, Rabu, Kamis, Jumat.'],
]);

it('rejects rows it cannot match to exactly one active employee', function (): void {
    $this->second->update(['status' => 'resigned']);

    $number = $this->first->employee_number;
    $gone = $this->second->employee_number;

    uploadRoster([
        ['nomor_karyawan', 'nama', '2026-12-07'],
        [$number, '', 'XPG'],
        [$number, '', 'XMLM'],
        [$gone, '', 'XPG'],
        ['', 'Tanpa Nomor', 'XPG'],
    ])->assertSessionHasErrors(['file' => implode("\n", [
        "Baris 3: nomor karyawan \"{$number}\" sudah ada di baris 2.",
        "Baris 4: nomor karyawan \"{$gone}\" tidak ditemukan atau tidak aktif.",
        'Baris 5: nomor karyawan kosong.',
    ])]);

    expect(ShiftSchedule::forTenant($this->tenantId)->count())->toBe(0);
});

it('numbers the lines as Excel does when blank rows are in between', function (): void {
    uploadRoster([
        ['nomor_karyawan', 'nama', '2026-12-07'],
        ['', '', ''],
        [$this->first->employee_number, '', 'SALAH'],
    ])->assertSessionHasErrors(['file' => 'Sel C3: shift "SALAH" tidak dikenal.']);
});

it('rejects a file without usable headings', function (array $header, string $message): void {
    uploadRoster([$header, [$this->first->employee_number, '', 'XPG', 'XPG']])
        ->assertSessionHasErrors(['file' => $message]);
})->with([
    'wrong first column' => [['nik', 'nama', '2026-12-07'], 'Kolom pertama harus "nomor_karyawan". Pakai template dari tombol Unduh Template.'],
    'no dates' => [['nomor_karyawan', 'nama'], 'Tidak ada kolom tanggal di berkas.'],
    'impossible date' => [['nomor_karyawan', 'nama', '2026-02-30'], 'Sel C1: "2026-02-30" bukan tanggal. Contoh yang benar: 2026-11-30.'],
    'same date twice' => [['nomor_karyawan', 'nama', '2026-12-07', '07/12/2026'], 'Sel D1: tanggal 2026-12-07 muncul dua kali.'],
]);

it('limits how many days one file or template may cover', function (): void {
    $header = ['nomor_karyawan', 'nama'];

    for ($day = 0; $day < 63; $day++) {
        $header[] = now()->startOfDay()->addDays($day)->toDateString();
    }

    uploadRoster([$header, [$this->first->employee_number, '', 'XPG']])
        ->assertSessionHasErrors(['file' => 'Maksimal 62 tanggal dalam satu berkas.']);

    actingAs($this->admin)
        ->get(route('avana.roster.template', ['start_date' => '2026-12-01', 'end_date' => '2027-01-31']))
        ->assertOk();

    actingAs($this->admin)
        ->get(route('avana.roster.template', ['start_date' => '2026-12-01', 'end_date' => '2027-02-01']))
        ->assertSessionHasErrors('end_date');
});

it('refuses a file that is not a spreadsheet', function (): void {
    actingAs($this->admin)
        ->post(route('avana.roster.import'), ['file' => UploadedFile::fake()->image('jadwal.png')])
        ->assertSessionHasErrors(['file' => 'Unggah berkas .xlsx, .xls atau .csv.']);
});

it('re-judges a day already clocked into', function (): void {
    Attendance::where('employee_id', $this->first->id)->whereDate('date', '2026-11-27')->delete();

    $attendance = Attendance::create([
        'tenant_id' => $this->tenantId,
        'employee_id' => $this->first->id,
        'branch_id' => $this->first->branch_id,
        'date' => '2026-11-27',
        'clock_in_at' => '2026-11-27 09:30:00',
        'status' => 'present',
        'late_minutes' => 0,
    ]);

    uploadRoster([
        ['nomor_karyawan', 'nama', '2026-11-27'],
        [$this->first->employee_number, '', 'XPG'],
    ])->assertSessionHasNoErrors();

    expect($attendance->fresh())
        ->status->toBe('late')
        ->late_minutes->toBe(150)
        ->shift_id->toBe($this->morning->id);
});

it('never reaches another company', function (): void {
    $other = Tenant::create(['name' => 'Lain', 'slug' => 'lain-uji', 'status' => 'active']);
    $foreignShift = rosterShift($other->id, 'XLAIN', 'Shift Lain', '08:00', '17:00');
    $outsider = Employee::create([
        'tenant_id' => $other->id,
        'employee_number' => 'LAIN-001',
        'full_name' => 'Karyawan Lain',
        'status' => 'active',
    ]);

    uploadRoster([
        ['nomor_karyawan', 'nama', '2026-12-07'],
        [$outsider->employee_number, '', 'XPG'],
        [$this->first->employee_number, '', $foreignShift->code],
    ])->assertSessionHasErrors(['file' => "Baris 2: nomor karyawan \"LAIN-001\" tidak ditemukan atau tidak aktif.\nSel C3: shift \"XLAIN\" tidak dikenal."]);

    expect(ShiftSchedule::where('employee_id', $outsider->id)->count())->toBe(0);
});

it('is closed to an employee without attendance rights', function (): void {
    $employee = User::where('tenant_id', $this->tenantId)
        ->whereHas('roles', fn ($query) => $query->where('code', 'employee'))
        ->firstOrFail();

    actingAs($employee)
        ->post(route('avana.roster.import'), ['file' => rosterFile([['nomor_karyawan']])])
        ->assertForbidden();

    actingAs($employee)
        ->get(route('avana.roster.template', ['start_date' => '2026-12-07', 'end_date' => '2026-12-09']))
        ->assertForbidden();
});

it('does not evaluate a name that looks like a formula', function (): void {
    $this->first->update(['full_name' => '=1+1']);

    $response = actingAs($this->admin)
        ->get(route('avana.roster.template', ['start_date' => '2026-12-07', 'end_date' => '2026-12-07']));

    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getSheetByName('Jadwal');
    $line = collect($sheet->toArray(null, false))->search(fn (array $row): bool => $row[0] === $this->first->employee_number) + 1;

    expect($sheet->getCell("B{$line}")->isFormula())->toBeFalse()
        ->and($sheet->getCell("B{$line}")->getValue())->toBe('=1+1');
});
