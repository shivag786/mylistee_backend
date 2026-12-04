<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kitchen hears about changes to an order it already has:
 *
 * - orders.kitchen_changes: what was added or taken off since the kitchen last
 *   marked it ready, e.g. [{name: "Samosa", addons: [], quantity: 2}] (+ added,
 *   - removed). Cleared when the kitchen marks the order ready.
 * - orders.kitchen_updated_at: when that last changed, so the kitchen screen
 *   can ring and show the order as "Updated".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->json('kitchen_changes')->nullable()->after('ready_at');
            $table->timestamp('kitchen_updated_at')->nullable()->after('kitchen_changes');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['kitchen_changes', 'kitchen_updated_at']);
        });
    }
};
