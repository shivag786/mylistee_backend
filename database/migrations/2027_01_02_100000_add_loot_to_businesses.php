<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Listee Loot: which shops have the game (off until the admin turns it on), and each finished play. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->boolean('loot_enabled')->default(false);
        });

        Schema::create('loot_plays', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 8); // web | app
            $table->unsignedSmallInteger('caught');
            $table->boolean('won');
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loot_plays');
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('loot_enabled'));
    }
};
