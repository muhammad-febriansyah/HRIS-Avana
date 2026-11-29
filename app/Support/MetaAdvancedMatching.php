<?php

namespace App\Support;

/**
 * Prepares a company registrant's contact details for Meta Pixel advanced
 * matching. Values are normalised and hashed here so the plain email and phone
 * never appear in page props or browser requests.
 *
 * Only people who submit a public company registration form pass through
 * this class. Employee and tenant user data must never be sent to Meta.
 */
final class MetaAdvancedMatching
{
    public const SESSION_KEY = 'metaPixelMatch';

    /**
     * Session flash data for the next page, empty while the feature is off.
     *
     * @return array<string, array{em: string, ph: string}>
     */
    public static function flashData(string $email, string $phone): array
    {
        $hashes = self::hashes($email, $phone);

        return $hashes === [] ? [] : [self::SESSION_KEY => $hashes];
    }

    /**
     * Normalised SHA-256 hashes, empty while the feature is off.
     *
     * @return array{}|array{em: string, ph: string}
     */
    public static function hashes(string $email, string $phone): array
    {
        if (! config('services.meta_pixel.advanced_matching')) {
            return [];
        }

        return [
            'em' => hash('sha256', self::normalizeEmail($email)),
            'ph' => hash('sha256', self::normalizePhone($phone)),
        ];
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Meta expects digits with the country code, so `0812…` becomes `62812…`.
     */
    private static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        return str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits;
    }
}
