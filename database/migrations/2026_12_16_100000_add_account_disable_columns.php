<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account disable / deactivate bookkeeping (no data changes, no enum changes, no foreign keys).
 *
 * - resident_accounts: disabled_at, disabled_reason, disabled_by, disabled_note.
 * - Staff tables (users, ERD user_management): deactivated_at, deactivated_reason, deactivated_by
 *   (prepared for the staff deactivation work; nothing reads them yet).
 *
 * Every step is guarded by hasTable/hasColumn, so it is safe on either schema and when re-run.
 */
return new class extends Migration
{
    private const STAFF_TABLES = ['users', 'user_management'];

    /** @var array<string, array{0: string, 1: int|null}> column => [type, length] */
    private const RESIDENT_COLUMNS = [
        'disabled_at' => ['timestamp', null],
        'disabled_reason' => ['string', 30],
        'disabled_by' => ['unsignedBigInteger', null],
        'disabled_note' => ['string', 255],
    ];

    /** @var array<string, array{0: string, 1: int|null}> */
    private const STAFF_COLUMNS = [
        'deactivated_at' => ['timestamp', null],
        'deactivated_reason' => ['string', 30],
        'deactivated_by' => ['unsignedBigInteger', null],
    ];

    public function up(): void
    {
        foreach (self::RESIDENT_COLUMNS as $column => $definition) {
            $this->addColumn('resident_accounts', $column, $definition);
        }

        foreach (self::STAFF_TABLES as $table) {
            foreach (self::STAFF_COLUMNS as $column => $definition) {
                $this->addColumn($table, $column, $definition);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::RESIDENT_COLUMNS) as $column) {
            $this->dropColumn('resident_accounts', $column);
        }

        foreach (self::STAFF_TABLES as $table) {
            foreach (array_keys(self::STAFF_COLUMNS) as $column) {
                $this->dropColumn($table, $column);
            }
        }
    }

    /**
     * @param  array{0: string, 1: int|null}  $definition
     */
    private function addColumn(string $table, string $column, array $definition): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }

        [$type, $length] = $definition;

        Schema::table($table, function (Blueprint $blueprint) use ($type, $length, $column): void {
            $length === null
                ? $blueprint->{$type}($column)->nullable()
                : $blueprint->{$type}($column, $length)->nullable();
        });
    }

    private function dropColumn(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropColumn($column);
        });
    }
};
