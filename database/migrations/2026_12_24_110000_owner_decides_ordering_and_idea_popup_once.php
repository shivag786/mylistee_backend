<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Taking orders is now only the owner's decision. Until today most shops had
 *   their switches on with no effect (the Listee team had not allowed ordering),
 *   so both switches start off everywhere: each owner turns on what they want,
 *   and it works at once. Nothing reads `ordering_approved` any more; it is
 *   left "on" so an older build of the API would not block a shop.
 * - users.ideas_popup_seen_at: the dashboard's ideas popup opens once per person.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'ideas_popup_seen_at')) {
            return;
        }
        DB::table('businesses')->update([
            'ordering_approved' => true,
            'orders_paused' => true,
            'table_orders_paused' => true,
        ]);
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('ideas_popup_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'ideas_popup_seen_at')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('ideas_popup_seen_at'));
        }
    }
};
