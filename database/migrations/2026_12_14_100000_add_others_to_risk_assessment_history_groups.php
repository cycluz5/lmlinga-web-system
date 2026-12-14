<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Risk Assessment "Others" option with a typed "Please specify" text.
 *
 * Legacy schema: risk_assessments gets red_flags_others, past_medical_others and
 * family_history_others (nullable varchar 255). The checkbox itself ("others") is
 * stored inside the existing JSON arrays.
 *
 * ERD schema: red_flags_assessment, past_medical_history and family_history get an
 * "others" flag and an "others_specify" text. Both are TEXT because the sibling
 * health columns are encrypted at rest (see AtRestColumns).
 *
 * Every step is guarded, so it is safe on either schema and when re-run.
 */
return new class extends Migration
{
    private const LEGACY_COLUMNS = ['red_flags_others', 'past_medical_others', 'family_history_others'];

    private const ERD_TABLES = ['red_flags_assessment', 'past_medical_history', 'family_history'];

    public function up(): void
    {
        if (Schema::hasTable('risk_assessments')) {
            foreach (self::LEGACY_COLUMNS as $column) {
                if (! Schema::hasColumn('risk_assessments', $column)) {
                    Schema::table('risk_assessments', function (Blueprint $table) use ($column): void {
                        $table->string($column, 255)->nullable();
                    });
                }
            }
        }

        foreach (self::ERD_TABLES as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }

            foreach (['others', 'others_specify'] as $column) {
                if (! Schema::hasColumn($name, $column)) {
                    Schema::table($name, function (Blueprint $table) use ($column): void {
                        $table->text($column)->nullable();
                    });
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('risk_assessments')) {
            foreach (self::LEGACY_COLUMNS as $column) {
                if (Schema::hasColumn('risk_assessments', $column)) {
                    Schema::table('risk_assessments', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        foreach (self::ERD_TABLES as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }

            foreach (['others', 'others_specify'] as $column) {
                if (Schema::hasColumn($name, $column)) {
                    Schema::table($name, function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }
    }
};
