<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers a household's previous number after a correction so old links
 * redirect to the new number. household_id holds the household key value
 * (ERD households.household_id or legacy households.id); no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('household_number_aliases')) {
            return;
        }

        Schema::create('household_number_aliases', function (Blueprint $table): void {
            $table->id();
            $table->string('old_number', 50)->unique();
            $table->unsignedBigInteger('household_id')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_number_aliases');
    }
};
