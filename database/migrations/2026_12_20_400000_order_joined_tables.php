<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One party on more than one table: T3's bill also holds T4 ("T3-A + T4"). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'joined_tables')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->json('joined_tables')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'joined_tables')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('joined_tables'));
        }
    }
};
