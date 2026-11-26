<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * The encrypter for salary figures, keyed separately from APP_KEY.
 *
 * APP_KEY signs sessions and cookies and decrypts the other PII columns; a
 * figure encrypted under it would fall with it. A key of its own means the
 * payroll tables stay ciphertext even when APP_KEY leaks, and the key can be
 * held, rotated and backed up on its own terms.
 */
final class PayrollCipher
{
    private const CIPHER = 'AES-256-CBC';

    private static ?Encrypter $encrypter = null;

    public static function encryptString(string $value): string
    {
        return self::encrypter()->encryptString($value);
    }

    /**
     * @throws DecryptException when the payload is not one this key (or a
     *                          previous one) produced
     */
    public static function decryptString(string $payload): string
    {
        return self::encrypter()->decryptString($payload);
    }

    /**
     * Whether a stored value is an encrypted payload rather than a plaintext
     * figure written before this column was encrypted.
     *
     * Decides between "legacy row, read as-is" and "ciphertext this key cannot
     * open" — the second must fail loudly, never fall back to a garbage value.
     */
    public static function looksEncrypted(string $value): bool
    {
        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            return false;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']);
    }

    public static function isConfigured(): bool
    {
        return filled(config('security.payroll.encryption_key'));
    }

    /** A fresh key in the `base64:` form the config expects. */
    public static function generateKey(): string
    {
        return 'base64:'.base64_encode(Encrypter::generateKey(self::CIPHER));
    }

    /** Forget the cached encrypter, so a changed config key takes effect. */
    public static function flush(): void
    {
        self::$encrypter = null;
    }

    private static function encrypter(): Encrypter
    {
        if (self::$encrypter !== null) {
            return self::$encrypter;
        }

        $key = (string) config('security.payroll.encryption_key');

        if ($key === '') {
            throw new RuntimeException(
                'PAYROLL_ENCRYPTION_KEY is not set. Run `php artisan avana:payroll-key` and keep a copy of the key off this server.'
            );
        }

        $previous = array_map(
            self::parseKey(...),
            (array) config('security.payroll.previous_keys', []),
        );

        return self::$encrypter = (new Encrypter(self::parseKey($key), self::CIPHER))
            ->previousKeys($previous);
    }

    private static function parseKey(string $key): string
    {
        return str_starts_with($key, 'base64:')
            ? (string) base64_decode(substr($key, 7), true)
            : $key;
    }
}
