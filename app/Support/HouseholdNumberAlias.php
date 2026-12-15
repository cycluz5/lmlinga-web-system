<?php

namespace App\Support;

use App\Models\Household;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Previous household numbers kept after a correction (household_number_aliases).
 * A live household number always wins over an alias.
 */
final class HouseholdNumberAlias
{
    private const TABLE = 'household_number_aliases';

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Current number of the household that once had $oldNumber, or null.
     */
    public static function currentNumberFor(string $oldNumber): ?string
    {
        if (! self::tableReady()) {
            return null;
        }

        $household = self::householdFor($oldNumber);

        return $household === null ? null : (string) $household->household_no;
    }

    /**
     * The household that once had $oldNumber, or null.
     */
    public static function householdFor(string $oldNumber): ?Household
    {
        if (! self::tableReady()) {
            return null;
        }

        $householdKey = DB::table(self::TABLE)
            ->where('old_number', $oldNumber)
            ->value('household_id');

        if ($householdKey === null) {
            return null;
        }

        $query = Household::query()->whereKey($householdKey);
        if (Schema::hasColumn('households', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first();
    }

    /**
     * Record a rename: keep earlier aliases pointing at the household and
     * drop any alias equal to the number it now holds.
     */
    public static function recordRename(mixed $householdKey, string $oldNumber, string $newNumber): void
    {
        if (! self::tableReady()) {
            return;
        }

        $now = now();

        DB::table(self::TABLE)->where('old_number', $newNumber)->delete();

        DB::table(self::TABLE)->updateOrInsert(
            ['old_number' => $oldNumber],
            ['household_id' => $householdKey, 'updated_at' => $now, 'created_at' => $now]
        );
    }

    /**
     * A household took $number (create or rename): it no longer redirects elsewhere.
     */
    public static function forget(string $number): void
    {
        if (! self::tableReady()) {
            return;
        }

        DB::table(self::TABLE)->where('old_number', $number)->delete();
    }
}
