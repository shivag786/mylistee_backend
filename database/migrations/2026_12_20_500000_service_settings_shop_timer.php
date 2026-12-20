<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The making-time timer on the shop's Orders page: off unless the shop turns it on. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('business_service_settings', 'shop_timer')) {
            Schema::table('business_service_settings', function (Blueprint $table) {
                $table->boolean('shop_timer')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_service_settings', 'shop_timer')) {
            Schema::table('business_service_settings', fn (Blueprint $table) => $table->dropColumn('shop_timer'));
        }
    }
};
