<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `won_at` was made as "on update current_timestamp" by the database (its habit with
 * the first timestamp of a table), so every change to a prize moved the day it was won.
 * It stays put now, and the moved ones get their day back: a prize is saved as it is won.
 *
 * `reminded_at`: when the customer was told that it ends soon, once for each prize.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rewards', function (Blueprint $table): void {
            $table->timestamp('won_at')->useCurrent()->change();
        });
        DB::table('rewards')->whereNotNull('created_at')->whereColumn('won_at', '>', 'created_at')
            ->update(['won_at' => DB::raw('created_at')]);

        if (! Schema::hasColumn('rewards', 'reminded_at')) {
            Schema::table('rewards', function (Blueprint $table): void {
                $table->timestamp('reminded_at')->nullable()->after('expires_at');
            });
        }
    }

    public function down(): void
    {
        Schema::table('rewards', function (Blueprint $table): void {
            $table->dropColumn('reminded_at');
        });
    }
};
