<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The next-visit message can carry one of the shop's own coupons (its terms). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('shop_next_visit_offers', 'coupon_id')) {
            Schema::table('shop_next_visit_offers', function (Blueprint $table) {
                $table->unsignedBigInteger('coupon_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shop_next_visit_offers', 'coupon_id')) {
            Schema::table('shop_next_visit_offers', fn (Blueprint $table) => $table->dropColumn('coupon_id'));
        }
    }
};
