<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Counter favourites (a star the shop puts on dishes it bills most, shown
 * first in the POS menu; customers never see it) and when a table's bill was
 * last printed (the table board shows it as "bill printed").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'pos_favourite')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('pos_favourite')->default(false);
            });
        }
        if (! Schema::hasColumn('orders', 'bill_printed_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('bill_printed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'pos_favourite')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('pos_favourite'));
        }
        if (Schema::hasColumn('orders', 'bill_printed_at')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('bill_printed_at'));
        }
    }
};
