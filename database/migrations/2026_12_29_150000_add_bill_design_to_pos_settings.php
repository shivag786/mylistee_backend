<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the shop laid out its printed bill (the order of the lines, their words,
 * size and side, and the logo). Null: the bill prints the standard way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('business_pos_settings', 'bill_design')) {
            return;
        }
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->json('bill_design')->nullable()->after('bill_footer');
        });
    }

    public function down(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->dropColumn('bill_design');
        });
    }
};
