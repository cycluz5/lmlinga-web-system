<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Server-generated temporary passwords for staff accounts.
 *
 * Generated with random_int (CSPRNG), emailed once to the account owner, valid for a limited time and
 * replaced at first login. Ambiguous characters (0 O 1 l I) are left out so the password can be typed
 * from an email without guessing.
 */
final class TemporaryPassword
{
    public const LENGTH = 12;

    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const LOWER = 'abcdefghijkmnopqrstuvwxyz';

    private const DIGITS = '23456789';

    private const SYMBOLS = '!@#$%^&*?-_+=';

    public static function generate(): string
    {
        $all = self::UPPER.self::LOWER.self::DIGITS.self::SYMBOLS;

        do {
            $chars = [
                self::pick(self::UPPER),
                self::pick(self::LOWER),
                self::pick(self::DIGITS),
                self::pick(self::SYMBOLS),
            ];

            while (count($chars) < self::LENGTH) {
                $chars[] = self::pick($all);
            }

            // Fisher-Yates shuffle with the CSPRNG.
            for ($i = count($chars) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
            }

            $password = implode('', $chars);
        } while (! StrongPassword::meetsRequirements($password));

        return $password;
    }

    public static function expiryHours(): int
    {
        return max(1, (int) config('lmlinga.temporary_password.expiry_hours', 24));
    }

    public static function expiresAt(?CarbonInterface $from = null): CarbonInterface
    {
        $start = $from !== null ? Carbon::instance($from) : Carbon::now();

        return $start->addHours(self::expiryHours());
    }

    private static function pick(string $set): string
    {
        return $set[random_int(0, strlen($set) - 1)];
    }
}
