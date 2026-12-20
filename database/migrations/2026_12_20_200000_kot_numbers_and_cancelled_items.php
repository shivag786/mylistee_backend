<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KOTs inside one bill: every line knows which KOT took it to the kitchen
 * (KOT 1, KOT 2…), and food taken off after the kitchen had it is kept on the
 * order as cancelled (struck out, not in the total) with an optional reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_items', 'kot_no')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedSmallInteger('kot_no')->nullable();
            });
        }
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'kot_count')) {
                $table->unsignedSmallInteger('kot_count')->default(1);
            }
            if (! Schema::hasColumn('orders', 'cancelled_items')) {
                $table->json('cancelled_items')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'kot_no')) {
            Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('kot_no'));
        }
        Schema::table('orders', function (Blueprint $table) {
            foreach (['kot_count', 'cancelled_items'] as $c) {
                if (Schema::hasColumn('orders', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
