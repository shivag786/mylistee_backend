<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each open bill on a table gets a letter: the first is T5-A, a second party
 * sharing the same table T5-B, and so on. Freed letters come back once their
 * bills close.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'table_bill')) {
            return;
        }
        Schema::table('orders', function (Blueprint $table) {
            $table->string('table_bill', 3)->nullable()->after('table_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'table_bill')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('table_bill');
            });
        }
    }
};
