<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Decides whether a staff account was ever "used".
 *
 * Delete is only offered (and only accepted server-side) for accounts that were
 * never used: the worker never completed first login (the temporary password is
 * still pending) AND no row in any other table points at the account. Every
 * doubt or error resolves to "not deletable" so history is never put at risk.
 */
final class StaffAccountActivity
{
    public const NOT_DELETABLE_MESSAGE = 'This account has been used. Deactivate it instead.';

    /**
     * Tables that reference staff without meaning "this account did something":
     * appointments are created together with the account, the rest are tokens/sessions.
     *
     * @var list<string>
     */
    private const IGNORED_TABLES = [
        'worker_appointments',
        'worker_appointment_zones',
        'staff_email_verifications',
        'sessions',
        'password_reset_tokens',
        'personal_access_tokens',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    /** Audit columns that record who changed/created an account, not account activity. */
    private const IGNORED_COLUMNS = ['deactivated_by'];

    /**
     * Known user-referencing columns, always checked in addition to what the
     * database reports (production may hold these without real foreign keys).
     *
     * @var array<string, list<string>>
     */
    private const KNOWN_REFERENCES = [
        'risk_assessments' => ['user_id'],
        'risk_assessment' => ['user_id'],
        'environmental_sanitation' => ['user_id'],
        'death_records' => ['submitted_by', 'verified_by'],
        'announcements' => ['posted_by_user_id'],
        'offline_sync_receipts' => ['actor_user_id'],
        'chatbot_datasets' => ['created_by_user_id'],
        'chatbot_dataset_versions' => ['created_by_user_id'],
        'chatbot_dataset_events' => ['actor_user_id'],
        'chatbot_terms' => ['created_by_user_id'],
        'chatbot_term_versions' => ['created_by_user_id'],
        'chatbot_term_events' => ['actor_user_id'],
    ];

    /** @var (Closure(): list<array{0: string, 1: string}>)|null */
    private static ?Closure $referenceResolver = null;

    /** Test seam: replace the foreign-key introspection (null restores it). */
    public static function useReferenceResolver(?Closure $resolver): void
    {
        self::$referenceResolver = $resolver;
    }

    public static function isDeletable(User $user): bool
    {
        try {
            if (! Schema::hasColumn($user->getTable(), 'temp_password_issued_at')
                || $user->temp_password_issued_at === null) {
                return false;
            }

            $id = $user->getKey();
            if ($id === null) {
                return false;
            }

            $references = self::referencingColumns($user->getTable(), $user->getKeyName());
            foreach (self::KNOWN_REFERENCES as $table => $columns) {
                foreach ($columns as $column) {
                    $references[] = [$table, $column];
                }
            }

            $seen = [];
            foreach ($references as [$table, $column]) {
                $key = $table.'.'.$column;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                if ($table === $user->getTable()
                    || in_array($table, self::IGNORED_TABLES, true)
                    || in_array($column, self::IGNORED_COLUMNS, true)) {
                    continue;
                }

                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    continue;
                }

                if (DB::table($table)->where($column, $id)->exists()) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Every [table, column] that references the staff key, per the database itself.
     * Throws when the database cannot be inspected; the caller treats that as "not deletable".
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function referencingColumns(string $staffTable, string $staffKey): array
    {
        if (self::$referenceResolver !== null) {
            return (self::$referenceResolver)();
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $found = [];

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = $connection->select(
                'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE '
                .'WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?',
                [$staffTable, $staffKey],
            );
            foreach ($rows as $row) {
                $found[] = [(string) $row->t, (string) $row->c];
            }

            return $found;
        }

        if ($driver === 'sqlite') {
            $tables = $connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
            foreach ($tables as $table) {
                $name = (string) $table->name;
                foreach ($connection->select('PRAGMA foreign_key_list("'.str_replace('"', '""', $name).'")') as $fk) {
                    if (strcasecmp((string) $fk->table, $staffTable) === 0
                        && ($fk->to === null || strcasecmp((string) $fk->to, $staffKey) === 0)) {
                        $found[] = [$name, (string) $fk->from];
                    }
                }
            }
        }

        return $found;
    }
}
