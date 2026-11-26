<?php

namespace App\Casts;

use App\Concerns\HasEncryptedFigures;
use App\Support\PayrollCipher;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A salary figure encrypted at rest under the payroll key.
 *
 * Reads exactly like the `decimal:2` cast it replaces — a string with two
 * decimals — so nothing downstream notices the column changed. The database
 * column is text, which is why SQL can no longer SUM, sort or compare it: see
 * {@see HasEncryptedFigures}, which does that work in PHP.
 *
 * A plain number in the column is a row written before encryption and reads
 * as-is; the backfill command rewrites it. A payload this key cannot open is
 * not guessed at — it throws, because a silent zero on a payslip is worse
 * than an error page.
 *
 * By default a missing value reads as "0.00", mirroring the old NOT NULL
 * DEFAULT 0 columns. Use `EncryptedDecimal::class.':nullable'` where null
 * means something.
 *
 * @implements CastsAttributes<string|null, mixed>
 */
class EncryptedDecimal implements CastsAttributes, ComparesCastableAttributes
{
    private readonly bool $nullable;

    public function __construct(?string $nullable = null)
    {
        $this->nullable = $nullable === 'nullable';
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $plain = self::reveal($value);

        if ($plain === null) {
            return $this->nullable ? null : '0.00';
        }

        return self::normalise($plain);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException("[{$key}] must be numeric to be stored as a salary figure.");
        }

        return PayrollCipher::encryptString(self::normalise($value));
    }

    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        $first = self::reveal($firstValue);
        $second = self::reveal($secondValue);

        if ($first === null || $second === null) {
            return $first === $second;
        }

        return self::normalise($first) === self::normalise($second);
    }

    /**
     * The plaintext behind a stored value, or null when nothing is stored.
     */
    public static function reveal(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        if (is_numeric($value)) {
            // Written before the column was encrypted.
            return $value;
        }

        if (! PayrollCipher::looksEncrypted($value)) {
            throw new DecryptException('A salary figure is neither a number nor a payroll ciphertext.');
        }

        return PayrollCipher::decryptString($value);
    }

    private static function normalise(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }
}
