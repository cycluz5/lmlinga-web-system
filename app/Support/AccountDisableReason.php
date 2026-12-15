<?php

namespace App\Support;

/**
 * Why an account was disabled / deactivated by the system or an admin.
 */
final class AccountDisableReason
{
    public const DECEASED = 'deceased';

    public const ADMIN = 'admin';

    /** Staff only: the worker resigned or their service ended. */
    public const ENDED_SERVICE = 'ended_service';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::DECEASED, self::ADMIN];
    }

    /**
     * Reasons an admin can choose when deactivating a staff account.
     *
     * @return list<string>
     */
    public static function forStaff(): array
    {
        return [self::ENDED_SERVICE, self::DECEASED, self::ADMIN];
    }

    /** Short label for staff chips and notes (ADMIN reads as "Other"). */
    public static function staffLabel(?string $reason): string
    {
        return match ($reason) {
            self::ENDED_SERVICE => 'Ended service',
            self::DECEASED => 'Deceased',
            self::ADMIN => 'Other',
            default => '',
        };
    }

    public static function label(?string $reason): string
    {
        return match ($reason) {
            self::DECEASED => 'Deceased',
            self::ADMIN => 'Admin decision',
            self::ENDED_SERVICE => 'Ended service',
            default => '',
        };
    }
}
