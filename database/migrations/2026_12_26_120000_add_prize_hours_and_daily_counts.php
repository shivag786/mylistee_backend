<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Prizes of the wheel and the games by the hour and with a daily count, and exact start and end times for the wheel. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['offers', 'game_prizes'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->time('daily_from')->nullable(); // null = all day
                $table->time('daily_to')->nullable();
                $table->unsignedSmallInteger('daily_limit')->nullable(); // null = no limit
            });
        }
        Schema::table('offers', function (Blueprint $table): void {
            // Exact times; null = the whole of the first / last day.
            $table->dateTime('live_from')->nullable();
            $table->dateTime('live_until')->nullable();
        });
        Schema::table('businesses', function (Blueprint $table): void {
            $table->string('spin_better_luck', 12)->nullable(); // null = off; a key of config spin.better_luck
        });
    }

    public function down(): void
    {
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('spin_better_luck'));
        Schema::table('offers', fn (Blueprint $table) => $table->dropColumn(['live_from', 'live_until']));
        foreach (['offers', 'game_prizes'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['daily_from', 'daily_to', 'daily_limit']));
        }
    }
};
