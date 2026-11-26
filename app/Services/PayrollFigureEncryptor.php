<?php

namespace App\Services;

use App\Models\PayrollRun;
use App\Support\PayrollCipher;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Converts stored salary figures between plaintext and payroll ciphertext.
 *
 * Works on raw rows rather than models so it can run inside a migration and
 * can tell a legacy plaintext value from an encrypted one. Every pass skips
 * what is already in the target form, so re-running it is harmless — the
 * `avana:encrypt-payroll` command exists precisely to re-run it.
 */
final class PayrollFigureEncryptor
{
    /**
     * Every encrypted salary column, by table.
     *
     * @var array<string, array{decimal: list<string>, json: list<string>}>
     */
    public const COLUMNS = [
        'payroll_run_items' => [
            'decimal' => [
                'gross_salary', 'taxable_gross', 'tax_deductible_premium', 'total_allowance',
                'total_deduction', 'bpjs_employee_total', 'bpjs_company_total', 'pph21_total', 'net_salary',
            ],
            'json' => ['calculation_snapshot'],
        ],
        'payroll_runs' => [
            'decimal' => ['total_gross', 'total_deduction', 'total_tax', 'total_net'],
            'json' => ['reconciliation'],
        ],
        'employee_salary_components' => [
            'decimal' => ['amount', 'previous_amount'],
            'json' => [],
        ],
        'salary_master_components' => [
            'decimal' => ['amount'],
            'json' => [],
        ],
        'salary_rapels' => [
            'decimal' => ['old_amount', 'new_amount'],
            'json' => [],
        ],
        'payroll_corrections' => [
            'decimal' => ['amount'],
            'json' => [],
        ],
    ];

    private const CHUNK = 500;

    /**
     * Encrypt every plaintext figure. Returns how many rows were rewritten.
     */
    public function encryptAll(): int
    {
        $rewritten = 0;

        foreach (self::COLUMNS as $table => $columns) {
            $rewritten += $this->rewrite($table, $columns, encrypt: true);
        }

        return $rewritten + $this->encryptAuditTrail();
    }

    /**
     * Decrypt every figure back to plaintext — the migration's way back down.
     */
    public function decryptAll(): int
    {
        $rewritten = 0;

        foreach (self::COLUMNS as $table => $columns) {
            $rewritten += $this->rewrite($table, $columns, encrypt: false);
        }

        return $rewritten;
    }

    /**
     * @param  array{decimal: list<string>, json: list<string>}  $columns
     */
    private function rewrite(string $table, array $columns, bool $encrypt): int
    {
        $names = [...$columns['decimal'], ...$columns['json']];
        $deriveTaxMethod = $encrypt && $table === 'payroll_run_items';
        $select = ['id', ...$names, ...($deriveTaxMethod ? ['tax_method'] : [])];
        $rewritten = 0;

        DB::table($table)->select($select)->orderBy('id')->chunkById(
            self::CHUNK,
            function ($rows) use ($table, $columns, $encrypt, $deriveTaxMethod, &$rewritten): void {
                foreach ($rows as $row) {
                    $changes = [];

                    foreach ($columns['decimal'] as $column) {
                        $value = $this->convertDecimal($row->{$column}, $encrypt);

                        if ($value !== false) {
                            $changes[$column] = $value;
                        }
                    }

                    foreach ($columns['json'] as $column) {
                        $value = $this->convertJson($row->{$column}, $encrypt);

                        if ($value !== false) {
                            $changes[$column] = $value;
                        }
                    }

                    if ($deriveTaxMethod && $row->tax_method === null) {
                        $method = $this->taxMethodOf($row->calculation_snapshot);

                        if ($method !== null) {
                            $changes['tax_method'] = $method;
                        }
                    }

                    if ($changes !== []) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                        $rewritten++;
                    }
                }
            },
        );

        return $rewritten;
    }

    /**
     * The value to write, or false when the stored one is already right.
     */
    private function convertDecimal(mixed $value, bool $encrypt): string|false
    {
        if ($value === null || $value === '') {
            return false;
        }

        $value = (string) $value;
        $isEncrypted = PayrollCipher::looksEncrypted($value);

        if ($encrypt) {
            return $isEncrypted
                ? false
                : PayrollCipher::encryptString((string) BigDecimal::of($value)->toScale(2, RoundingMode::HalfUp));
        }

        return $isEncrypted ? $this->decryptOrKeep($value) : false;
    }

    private function convertJson(mixed $value, bool $encrypt): string|false
    {
        if ($value === null || $value === '') {
            return false;
        }

        $value = (string) $value;
        $isEncrypted = PayrollCipher::looksEncrypted($value);

        if ($encrypt) {
            return $isEncrypted ? false : PayrollCipher::encryptString($value);
        }

        return $isEncrypted ? $this->decryptOrKeep($value) : false;
    }

    /**
     * A value this key cannot open is left alone on the way down rather than
     * destroyed.
     */
    private function decryptOrKeep(string $value): string|false
    {
        try {
            return PayrollCipher::decryptString($value);
        } catch (Throwable) {
            return false;
        }
    }

    private function taxMethodOf(mixed $snapshot): ?string
    {
        if ($snapshot === null || $snapshot === '') {
            return null;
        }

        $snapshot = (string) $snapshot;

        try {
            $json = PayrollCipher::looksEncrypted($snapshot) ? PayrollCipher::decryptString($snapshot) : $snapshot;
        } catch (Throwable) {
            return null;
        }

        $method = data_get(json_decode($json, true), 'tax.method');

        return is_string($method) && $method !== '' ? $method : null;
    }

    /**
     * The audit trail copied run totals verbatim before they were encrypted.
     * Encrypt those copies too, or the audit table is a plaintext index of
     * every payroll the tenant ever ran.
     */
    private function encryptAuditTrail(): int
    {
        $columns = [...self::COLUMNS['payroll_runs']['decimal'], ...self::COLUMNS['payroll_runs']['json']];
        $rewritten = 0;

        DB::table('audit_logs')
            ->select(['id', 'old_values', 'new_values'])
            ->where('auditable_type', (new PayrollRun)->getMorphClass())
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($rows) use ($columns, &$rewritten): void {
                foreach ($rows as $row) {
                    $changes = [];

                    foreach (['old_values', 'new_values'] as $field) {
                        $values = json_decode((string) $row->{$field}, true);

                        if (! is_array($values)) {
                            continue;
                        }

                        $touched = false;

                        foreach ($columns as $column) {
                            $value = $values[$column] ?? null;

                            if ($value === null || (is_string($value) && PayrollCipher::looksEncrypted($value))) {
                                continue;
                            }

                            $values[$column] = PayrollCipher::encryptString(
                                is_scalar($value) ? (string) $value : (string) json_encode($value),
                            );
                            $touched = true;
                        }

                        if ($touched) {
                            $changes[$field] = json_encode($values);
                        }
                    }

                    if ($changes !== []) {
                        DB::table('audit_logs')->where('id', $row->id)->update($changes);
                        $rewritten++;
                    }
                }
            });

        return $rewritten;
    }
}
