<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suggestions that sell a little more, set up once by the shop:
 *  - products.pairs_with: dishes the shop says go well with this one;
 *  - business_service_settings.upsell: which kinds of suggestion are on
 *    (add-ons, bigger size, goes-well-with, bought-together, bill target,
 *    while-you-wait);
 *  - business_service_settings.wait_items: what to offer while the food is made.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'pairs_with')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->json('pairs_with')->nullable();
            });
        }
        if (! Schema::hasColumn('business_service_settings', 'upsell')) {
            Schema::table('business_service_settings', function (Blueprint $table): void {
                $table->json('upsell')->nullable();
                $table->json('wait_items')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_service_settings', 'upsell')) {
            Schema::table('business_service_settings', function (Blueprint $table): void {
                $table->dropColumn(['upsell', 'wait_items']);
            });
        }
        if (Schema::hasColumn('products', 'pairs_with')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('pairs_with');
            });
        }
    }
};
