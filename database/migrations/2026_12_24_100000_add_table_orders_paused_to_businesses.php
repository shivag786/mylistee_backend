<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table-QR orders get their own switch, apart from online ones (orders_paused).
 * A shop that had paused orders had paused both, so it starts that way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('businesses', 'table_orders_paused')) {
            return;
        }
        Schema::table('businesses', function (Blueprint $table): void {
            $table->boolean('table_orders_paused')->default(false);
        });
        DB::table('businesses')->where('orders_paused', true)->update(['table_orders_paused' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('businesses', 'table_orders_paused')) {
            Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('table_orders_paused'));
        }
    }
};
