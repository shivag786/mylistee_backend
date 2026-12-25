<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Food Tower: a shop's run of a game, its prizes, and every play. All additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('game', 16);
            $table->unsignedSmallInteger('hours');
            $table->unsignedTinyInteger('show_prizes');
            $table->boolean('message_winners')->default(false); // WhatsApp, paid by the shop
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'game', 'ends_at']);
        });

        Schema::create('game_prizes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('game_run_id')->constrained('game_runs')->cascadeOnDelete();
            $table->string('kind', 12); // product | combo
            $table->json('items'); // [{product_id, name, quantity}]
            $table->string('name');
            $table->decimal('normal_price', 10, 2);
            $table->decimal('price', 10, 2);
            $table->timestamps();
        });

        Schema::create('game_plays', function (Blueprint $table): void {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('game_run_id')->constrained('game_runs')->cascadeOnDelete();
            $table->string('game', 16);
            $table->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('layers')->nullable(); // null = never finished
            $table->boolean('won')->default(false);
            $table->json('prize_ids')->nullable(); // shown to the winner
            $table->unsignedSmallInteger('coins')->default(0); // sure even after losing
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
            $table->index(['business_id', 'game', 'created_at']);
            $table->index(['customer_id', 'business_id', 'claimed_at']);
        });

        Schema::table('rewards', function (Blueprint $table): void {
            $table->foreignId('game_prize_id')->nullable()->constrained('game_prizes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rewards', fn (Blueprint $table) => $table->dropConstrainedForeignId('game_prize_id'));
        Schema::dropIfExists('game_plays');
        Schema::dropIfExists('game_prizes');
        Schema::dropIfExists('game_runs');
    }
};
