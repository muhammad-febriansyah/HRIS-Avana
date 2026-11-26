<?php

namespace App\Casts;

use App\Support\PayrollCipher;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use JsonException;

/**
 * A JSON document of salary detail encrypted at rest under the payroll key —
 * the per-line payslip breakdown, an import's reconciliation.
 *
 * Reads exactly like the `array` cast it replaces. Plain JSON in the column
 * is a row written before encryption and reads as-is; the backfill command
 * rewrites it.
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, mixed>
 */
class EncryptedJson implements CastsAttributes, ComparesCastableAttributes
{
    /**
     * @return array<array-key, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return self::reveal($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        // Encoded exactly as the `array` cast it replaces did, so a snapshot
        // reads back identically (20000 stays an int, not 20000.0).
        return PayrollCipher::encryptString(json_encode($value, JSON_THROW_ON_ERROR));
    }

    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return self::reveal($firstValue) === self::reveal($secondValue);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public static function reveal(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        if (! PayrollCipher::looksEncrypted($value)) {
            try {
                // Written before the column was encrypted.
                $legacy = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new DecryptException('A payroll document is neither JSON nor a payroll ciphertext.');
            }

            return is_array($legacy) ? $legacy : null;
        }

        $decoded = json_decode(PayrollCipher::decryptString($value), true);

        return is_array($decoded) ? $decoded : null;
    }
}
