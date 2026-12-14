<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary passwords replace the first-login email code.
 *
 * - Staff tables (users, ERD user_management): temp_password_expires_at (nullable). Legacy rows stay NULL.
 * - resident_accounts: must_change_password (default false), temp_password_issued_at and
 *   temp_password_expires_at, prepared for resident temporary passwords. No email_verified_at is assumed.
 * - Data step: any worker still waiting for the removed email code is marked verified so nobody stays locked
 *   out; they keep temp_password_issued_at and go through the change-password page.
 *
 * Every step is guarded by hasTable/hasColumn, so it is safe on either schema and when re-run.
 */
return new class extends Migration
{
    private const STAFF_TABLES = ['users', 'user_management'];

    public function up(): void
    {
        foreach (self::STAFF_TABLES as $table) {
            $this->addTimestamp($table, 'temp_password_expires_at');
        }

        if (Schema::hasTable('resident_accounts')) {
            if (! Schema::hasColumn('resident_accounts', 'must_change_password')) {
                Schema::table('resident_accounts', function (Blueprint $blueprint): void {
                    $blueprint->boolean('must_change_password')->nullable()->default(false);
                });
            }
            $this->addTimestamp('resident_accounts', 'temp_password_issued_at');
            $this->addTimestamp('resident_accounts', 'temp_password_expires_at');
        }

        if (Schema::hasTable('staff_email_verifications') && Schema::hasColumn('staff_email_verifications', 'verified_at')) {
            DB::table('staff_email_verifications')
                ->whereNull('verified_at')
                ->update(['verified_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::STAFF_TABLES as $table) {
            $this->dropColumn($table, 'temp_password_expires_at');
        }

        foreach (['must_change_password', 'temp_password_issued_at', 'temp_password_expires_at'] as $column) {
            $this->dropColumn('resident_accounts', $column);
        }
    }

    private function addTimestamp(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->timestamp($column)->nullable();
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
