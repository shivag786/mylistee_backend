<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print the kitchen ticket by itself the moment an order is accepted. Off by
 * default: the KOT goes when someone taps "KOT" on the order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->boolean('kot_on_accept')->default(false)->after('kot_pickup');
        });
    }

    public function down(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->dropColumn('kot_on_accept');
        });
    }
};
