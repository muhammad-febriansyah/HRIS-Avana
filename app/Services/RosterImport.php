<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Support\Roster;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Both directions of the "Jadwal Absensi" workbook: what the template is
 * pre-filled with, and reading a filled-in one back into the roster.
 *
 * All or nothing: one unusable cell rejects the file rather than leaving half
 * a crew on the new roster and half on the old one. A blank cell leaves the
 * day as it is, so a file covering one team never clears another's.
 */
final class RosterImport
{
    /** Enough for two full months; keeps one file from writing a year. */
    public const MAX_DAYS = 62;

    public const MAX_ROWS = 2000;

    public const DAY_OFF = 'OFF';

    /** @var list<string> */
    private const DAY_OFF_TOKENS = [self::DAY_OFF, 'LIBUR'];

    /** The first column that holds a date; number and name come before it. */
    private const FIRST_DATE_COLUMN = 2;

    /** Errors shown at once; a wholly wrong file would otherwise list thousands. */
    private const MAX_ERRORS = 10;

    /** @var array<int, string> */
    private const DAY_LABELS = [
        0 => 'Min', 1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab',
    ];

    /**
     * @return array{
     *     headings: list<string>,
     *     rows: array<int, array<int, string>>,
     *     shifts: list<array{0: string, 1: string, 2: string}>
     * }
     */
    public function template(int $tenantId, Carbon $start, Carbon $end): array
    {
        $dates = [];

        for ($date = $start->copy()->startOfDay(); $date->lessThanOrEqualTo($end); $date->addDay()) {
            $dates[$date->toDateString()] = $date->toDateString().' '.self::DAY_LABELS[$date->dayOfWeek];
        }

        $shifts = Shift::forTenant($tenantId)->where('status', 'active')->orderBy('start_time')->get();
        $tokens = $this->tokensById($shifts);
        $schedules = $this->schedulesBetween($tenantId, $start->toDateString(), $end->toDateString());

        $rows = Employee::forTenant($tenantId)
            ->where('status', 'active')
            ->whereNotNull('employee_number')
            ->where('employee_number', '!=', '')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'employee_number'])
            ->map(function (Employee $employee) use ($dates, $schedules, $tokens): array {
                $row = [(string) $employee->employee_number, (string) $employee->full_name];

                foreach (array_keys($dates) as $date) {
                    $schedule = $schedules->get($employee->id.'|'.$date);

                    $row[] = match (true) {
                        $schedule === null => '',
                        $schedule->shift_id === null => self::DAY_OFF,
                        // A shift since switched off cannot be chosen again;
                        // blank leaves that day as it is.
                        default => $tokens[$schedule->shift_id] ?? '',
                    };
                }

                return $row;
            })
            ->values()
            ->all();

        $list = [];

        foreach ($shifts as $shift) {
            if (isset($tokens[$shift->id])) {
                $list[] = [
                    $tokens[$shift->id],
                    (string) $shift->name,
                    substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5),
                ];
            }
        }

        $list[] = [self::DAY_OFF, 'Libur', ''];

        return [
            'headings' => ['nomor_karyawan', 'nama', ...array_values($dates)],
            'rows' => $rows,
            'shifts' => $list,
        ];
    }

    /**
     * Write a filled-in sheet to the roster.
     *
     * @param  array<int, array<int, mixed>>  $sheet
     * @return array{changed: int, unchanged: int, employees: int}
     *
     * @throws ValidationException
     */
    public function import(int $tenantId, array $sheet): array
    {
        $rows = array_map(
            static fn ($row): array => array_map(
                static fn ($value): string => trim((string) ($value ?? '')),
                array_values((array) $row),
            ),
            array_values($sheet),
        );

        $dates = $this->readHeader($rows[0] ?? []);
        $body = array_slice($rows, 1, null, true);

        // Trailing formatted-but-empty rows do not count against the limit.
        $body = array_filter($body, static fn (array $row): bool => implode('', $row) !== '');

        if (count($body) > self::MAX_ROWS) {
            $this->fail([sprintf('Maksimal %d karyawan dalam satu berkas.', self::MAX_ROWS)]);
        }

        $shifts = Shift::forTenant($tenantId)->where('status', 'active')->get()->keyBy('id');
        $tokens = $this->idsByToken($shifts);
        $employees = Employee::forTenant($tenantId)
            ->where('status', 'active')
            ->whereNotNull('employee_number')
            ->get(['id', 'employee_number'])
            ->groupBy(fn (Employee $employee): string => $this->normalise((string) $employee->employee_number));

        $errors = [];
        $seen = [];

        /** @var array<int, array<string, int|null>> $wanted */
        $wanted = [];

        foreach ($body as $index => $row) {
            $line = $index + 1;
            $number = $row[0] ?? '';
            $matches = $employees->get($this->normalise($number));

            if ($number === '' || $matches === null) {
                $errors[] = $number === ''
                    ? "Baris {$line}: nomor karyawan kosong."
                    : "Baris {$line}: nomor karyawan \"{$number}\" tidak ditemukan atau tidak aktif.";

                continue;
            }

            if ($matches->count() > 1) {
                $errors[] = "Baris {$line}: nomor karyawan \"{$number}\" dipakai lebih dari satu karyawan.";

                continue;
            }

            $employeeId = (int) $matches->first()->id;

            if (isset($seen[$employeeId])) {
                $errors[] = "Baris {$line}: nomor karyawan \"{$number}\" sudah ada di baris {$seen[$employeeId]}.";

                continue;
            }

            $seen[$employeeId] = $line;

            foreach ($dates as $column => $date) {
                $value = $row[$column] ?? '';

                if ($value === '') {
                    continue;
                }

                $token = $this->normalise($value);
                $cell = Coordinate::stringFromColumnIndex($column + 1).$line;

                if (in_array($token, self::DAY_OFF_TOKENS, true)) {
                    $wanted[$employeeId][$date] = null;

                    continue;
                }

                $ids = $tokens[$token] ?? [];

                if (count($ids) !== 1) {
                    $errors[] = $ids === []
                        ? "Sel {$cell}: shift \"{$value}\" tidak dikenal."
                        : "Sel {$cell}: \"{$value}\" dipakai lebih dari satu shift, tulis yang lain (kode atau nama).";

                    continue;
                }

                $wanted[$employeeId][$date] = $ids[0];
            }
        }

        if ($errors === [] && $wanted === []) {
            $errors[] = 'Berkas tidak berisi jadwal yang bisa dibaca.';
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        return DB::transaction(fn (): array => $this->write($tenantId, $wanted, array_values($dates), $shifts, $seen, $dates));
    }

    /**
     * Apply only the days that actually differ, so re-uploading a template
     * touches nothing it did not change.
     *
     * @param  array<int, array<string, int|null>>  $wanted
     * @param  non-empty-list<string>  $days
     * @param  Collection<int, Shift>  $shifts
     * @param  array<int, int>  $lines
     * @param  array<int, string>  $columns
     * @return array{changed: int, unchanged: int, employees: int}
     */
    private function write(int $tenantId, array $wanted, array $days, Collection $shifts, array $lines, array $columns): array
    {
        $existing = $this->schedulesBetween($tenantId, min($days), max($days), array_keys($wanted));
        $columnOf = array_flip($columns);

        $errors = [];
        $insert = [];
        /** @var array<int|string, list<int>> $updates */
        $updates = [];
        /** @var array<string, int|null> $touched */
        $touched = [];
        $unchanged = 0;
        $now = now();

        foreach ($wanted as $employeeId => $cells) {
            foreach ($cells as $date => $shiftId) {
                $schedule = $existing->get($employeeId.'|'.$date);

                if ($schedule !== null && ($schedule->shift_id === null ? null : (int) $schedule->shift_id) === $shiftId) {
                    $unchanged++;

                    continue;
                }

                $shift = $shiftId !== null ? $shifts->get($shiftId) : null;

                // The same rule assigning by hand obeys.
                if ($shift !== null && ! Roster::runsOn($shift, $date)) {
                    $errors[] = sprintf(
                        'Sel %s: %s hanya berjalan pada hari %s.',
                        Coordinate::stringFromColumnIndex($columnOf[$date] + 1).$lines[$employeeId],
                        $shift->name,
                        implode(', ', Roster::dayNames($shift)),
                    );

                    continue;
                }

                $touched[$employeeId.'|'.$date] = $shiftId;

                if ($schedule !== null) {
                    $updates[$shiftId ?? ''][] = (int) $schedule->id;

                    continue;
                }

                $insert[] = [
                    'tenant_id' => $tenantId,
                    'employee_id' => $employeeId,
                    'shift_id' => $shiftId,
                    'date' => $date,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        foreach (array_chunk($insert, 500) as $chunk) {
            ShiftSchedule::insert($chunk);
        }

        foreach ($updates as $shiftId => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                ShiftSchedule::forTenant($tenantId)
                    ->whereIn('id', $chunk)
                    ->update(['shift_id' => $shiftId === '' ? null : $shiftId]);
            }
        }

        $this->reconcile($tenantId, $touched, min($days), max($days), $shifts);

        return [
            'changed' => count($touched),
            'unchanged' => $unchanged,
            'employees' => count(array_unique(array_map(
                static fn (string $key): string => explode('|', $key)[0],
                array_keys($touched),
            ))),
        ];
    }

    /**
     * Re-judge days already clocked into, as every other roster write does.
     * Only those days are visited — a month for a whole company is thousands
     * of cells, nearly all still in the future.
     *
     * @param  array<string, int|null>  $touched
     * @param  Collection<int, Shift>  $shifts
     */
    private function reconcile(int $tenantId, array $touched, string $from, string $until, Collection $shifts): void
    {
        Attendance::forTenant($tenantId)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $until)
            ->whereNotNull('clock_in_at')
            ->get(['employee_id', 'date'])
            ->each(function (Attendance $attendance) use ($tenantId, $touched, $shifts): void {
                $date = Carbon::parse($attendance->date)->format('Y-m-d');
                $key = $attendance->employee_id.'|'.$date;

                if (! array_key_exists($key, $touched)) {
                    return;
                }

                $shiftId = $touched[$key];

                Roster::reconcileAttendance(
                    $tenantId,
                    (int) $attendance->employee_id,
                    $date,
                    $shiftId !== null ? $shifts->get($shiftId) : null,
                );
            });
    }

    /**
     * The date each column holds, keyed by column index.
     *
     * @param  array<int, string>  $header
     * @return non-empty-array<int, string>
     *
     * @throws ValidationException
     */
    private function readHeader(array $header): array
    {
        if ($this->normalise($header[0] ?? '') !== 'NOMOR_KARYAWAN') {
            $this->fail(['Kolom pertama harus "nomor_karyawan". Pakai template dari tombol Unduh Template.']);
        }

        $dates = [];
        $errors = [];

        foreach ($header as $column => $text) {
            if ($column < self::FIRST_DATE_COLUMN || $text === '') {
                continue;
            }

            $cell = Coordinate::stringFromColumnIndex($column + 1).'1';
            $date = $this->parseDate($text);

            if ($date === null) {
                $errors[] = "Sel {$cell}: \"{$text}\" bukan tanggal. Contoh yang benar: 2026-11-30.";

                continue;
            }

            if (in_array($date, $dates, true)) {
                $errors[] = "Sel {$cell}: tanggal {$date} muncul dua kali.";

                continue;
            }

            $dates[$column] = $date;
        }

        if ($errors === [] && $dates === []) {
            $errors[] = 'Tidak ada kolom tanggal di berkas.';
        }

        if ($errors === [] && count($dates) > self::MAX_DAYS) {
            $errors[] = sprintf('Maksimal %d tanggal dalam satu berkas.', self::MAX_DAYS);
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        return $dates;
    }

    /**
     * Reads the template's own "2026-11-30 Sen", the day-first dates Excel
     * shows on an Indonesian machine, and the serial number it stores once
     * somebody retypes the header as a real date.
     */
    private function parseDate(string $text): ?string
    {
        if (preg_match('/\A(\d{4})-(\d{1,2})-(\d{1,2})(?:\s.*)?\z/u', $text, $part) === 1) {
            return $this->dateFrom((int) $part[1], (int) $part[2], (int) $part[3]);
        }

        if (preg_match('/\A(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})\z/', $text, $part) === 1) {
            return $this->dateFrom((int) $part[3], (int) $part[2], (int) $part[1]);
        }

        // 36526 is 2000-01-01, 73050 is 2099-12-31.
        if (preg_match('/\A\d{5}\z/', $text) === 1 && (int) $text >= 36526 && (int) $text <= 73050) {
            return ExcelDate::excelToDateTimeObject((int) $text)->format('Y-m-d');
        }

        return null;
    }

    private function dateFrom(int $year, int $month, int $day): ?string
    {
        return $year >= 2000 && $year < 2100 && checkdate($month, $day, $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }

    /**
     * @param  list<int>|null  $employeeIds
     * @return Collection<string, ShiftSchedule>
     */
    private function schedulesBetween(int $tenantId, string $from, string $until, ?array $employeeIds = null): Collection
    {
        return ShiftSchedule::forTenant($tenantId)
            ->when($employeeIds !== null, fn ($query) => $query->whereIn('employee_id', $employeeIds))
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $until)
            ->get(['id', 'employee_id', 'shift_id', 'date'])
            ->keyBy(fn (ShiftSchedule $schedule): string => $schedule->employee_id.'|'.Carbon::parse($schedule->date)->format('Y-m-d'));
    }

    /**
     * What the template writes for each shift: its code, or its name when the
     * code is missing, shared, or spelled like a day off.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return array<int, string>
     */
    private function tokensById(Collection $shifts): array
    {
        $byToken = $this->idsByToken($shifts);
        $tokens = [];

        foreach ($shifts as $shift) {
            foreach ([(string) $shift->code, (string) $shift->name] as $candidate) {
                if (($byToken[$this->normalise($candidate)] ?? []) === [(int) $shift->id]) {
                    $tokens[$shift->id] = trim($candidate);

                    break;
                }
            }
        }

        return $tokens;
    }

    /**
     * Every shift a cell text could mean, by code or by name. More than one is
     * an ambiguity the reader reports instead of guessing.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return array<string, list<int>>
     */
    private function idsByToken(Collection $shifts): array
    {
        $tokens = [];

        foreach ($shifts as $shift) {
            foreach (array_unique([$this->normalise((string) $shift->code), $this->normalise((string) $shift->name)]) as $token) {
                if ($token !== '' && ! in_array($token, self::DAY_OFF_TOKENS, true)) {
                    $tokens[$token][] = (int) $shift->id;
                }
            }
        }

        return $tokens;
    }

    private function normalise(string $value): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    /**
     * @param  list<string>  $errors
     *
     * @throws ValidationException
     */
    private function fail(array $errors): never
    {
        $shown = array_slice($errors, 0, self::MAX_ERRORS);
        $hidden = count($errors) - count($shown);

        if ($hidden > 0) {
            $shown[] = "…dan {$hidden} kesalahan lain.";
        }

        throw ValidationException::withMessages(['file' => implode("\n", $shown)]);
    }
}
