<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Reads a "Tarif Lembur" table — basic wage, overtime rate per hour — out of
 * an uploaded workbook.
 *
 * The table may sit on any sheet and under any title rows: the header is the
 * first row naming both a wage column ("Gaji") and a rate column ("Tarif" or
 * "Upah Lembur"). When a sheet carries the same figure twice — once in
 * thousands as the source wrote it, once converted to rupiah — the column
 * whose header says "Rupiah" wins, so a client's own recap reads as it is.
 */
final class OvertimeBandSheet
{
    /** A basic wage below this was almost certainly written in thousands. */
    private const MIN_PLAUSIBLE_BASIC = 100_000;

    /**
     * @param  array<int, array<int, array<int, mixed>>>  $sheets  sheets of rows of cells
     * @return list<array{min_basic: float, hourly_rate: float}>
     *
     * @throws ValidationException when no table is found or a row is unusable
     */
    public static function parse(array $sheets): array
    {
        foreach ($sheets as $rows) {
            $table = self::findTable(array_values($rows));

            if ($table !== null) {
                return self::readBands(...$table);
            }
        }

        throw ValidationException::withMessages([
            'file' => 'Tidak ada tabel dengan kolom "Gaji" dan "Tarif" di berkas ini.',
        ]);
    }

    /**
     * The header row and the wage and rate columns, or null when the sheet
     * has no such table.
     *
     * @param  list<array<int, mixed>>  $rows
     * @return array{0: list<array<int, mixed>>, 1: int, 2: int, 3: int}|null
     */
    private static function findTable(array $rows): ?array
    {
        foreach ($rows as $index => $row) {
            $wage = self::pickColumn($row, '/gaji/i');
            $rate = self::pickColumn($row, '/tarif|upah\s*lembur/i');

            if ($wage !== null && $rate !== null && $wage !== $rate) {
                return [$rows, $index, $wage, $rate];
            }
        }

        return null;
    }

    /**
     * The column whose header matches, preferring one that says it holds
     * rupiah.
     *
     * @param  array<int, mixed>  $row
     */
    private static function pickColumn(array $row, string $pattern): ?int
    {
        $matches = [];

        foreach ($row as $column => $cell) {
            if (is_string($cell) && preg_match($pattern, $cell) === 1) {
                $matches[$column] = $cell;
            }
        }

        if ($matches === []) {
            return null;
        }

        foreach ($matches as $column => $header) {
            if (stripos($header, 'rupiah') !== false) {
                return $column;
            }
        }

        return array_key_first($matches);
    }

    /**
     * @param  list<array<int, mixed>>  $rows
     * @return list<array{min_basic: float, hourly_rate: float}>
     */
    private static function readBands(array $rows, int $headerIndex, int $wageColumn, int $rateColumn): array
    {
        $bands = [];
        $errors = [];

        foreach (array_slice($rows, $headerIndex + 1, preserve_keys: true) as $index => $row) {
            $line = $index + 1;
            $basic = self::number($row[$wageColumn] ?? null);
            $rate = self::number($row[$rateColumn] ?? null);

            if ($basic === null && $rate === null) {
                continue;
            }

            if ($basic === null || $rate === null) {
                $errors[] = "Baris {$line}: gaji pokok dan tarif harus sama-sama diisi angka.";

                continue;
            }

            if ($basic < self::MIN_PLAUSIBLE_BASIC) {
                $errors[] = sprintf('Baris %d: gaji pokok %s terlalu kecil — tulis dalam rupiah penuh (contoh 3000000, bukan 3.000).', $line, self::shown($basic));

                continue;
            }

            if ($rate <= 0) {
                $errors[] = "Baris {$line}: tarif per jam harus lebih dari 0.";

                continue;
            }

            $key = (string) round($basic);

            if (isset($bands[$key])) {
                // The client's own recap repeats a rate for neighbouring wages
                // freely; the same wage twice is a typo only if the rates differ.
                if ($bands[$key]['hourly_rate'] !== $rate) {
                    $errors[] = sprintf('Baris %d: gaji pokok %s muncul dua kali dengan tarif berbeda.', $line, self::shown($basic));
                }

                continue;
            }

            $bands[$key] = ['min_basic' => $basic, 'hourly_rate' => $rate];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'file' => implode("\n", array_slice($errors, 0, 5)).(count($errors) > 5 ? "\n…dan ".(count($errors) - 5).' baris lainnya.' : ''),
            ]);
        }

        if ($bands === []) {
            throw ValidationException::withMessages([
                'file' => 'Tabel tarif lembur ditemukan, tapi belum ada barisnya.',
            ]);
        }

        $bands = array_values($bands);
        usort($bands, fn (array $a, array $b): int => $a['min_basic'] <=> $b['min_basic']);

        return $bands;
    }

    /**
     * A cell as a number: a numeric cell as it is, a text cell written the
     * Indonesian way ("Rp 3.000.000", "22.000,50") with its separators read.
     */
    private static function number(mixed $cell): ?float
    {
        if (is_int($cell) || is_float($cell)) {
            return (float) $cell;
        }

        if (! is_string($cell)) {
            return null;
        }

        $text = trim(str_ireplace('rp', '', $cell));

        if ($text === '') {
            return null;
        }

        $text = str_replace([' ', '.'], '', $text);
        $text = str_replace(',', '.', $text);

        return is_numeric($text) ? (float) $text : null;
    }

    private static function shown(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }
}
