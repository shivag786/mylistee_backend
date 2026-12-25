<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A customer account for showing the games to shops, and a game's smaller prize for getting part of the way. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_demo')->default(false);
        });
        Schema::table('game_prizes', function (Blueprint $table): void {
            // Won from this many layers on, even after losing. Null = a prize for finishing.
            $table->unsignedTinyInteger('at_layer')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_demo'));
        Schema::table('game_prizes', fn (Blueprint $table) => $table->dropColumn('at_layer'));
    }
};
