<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The shop's own word for a party at a shared table: "T5-B · Seat 2". */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'table_tag')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('table_tag', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'table_tag')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('table_tag'));
        }
    }
};
