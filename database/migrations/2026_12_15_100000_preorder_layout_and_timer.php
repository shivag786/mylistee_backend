<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-orders for every kind of shop, with a making-time timer:
 *  - business_service_settings.layout: "tables" (cafe with tables) or "counter"
 *    (stall / cart / vending zone: no tables, pickup with a token);
 *  - business_service_settings.prep_minutes: the shop's usual making time,
 *    pre-picked when it accepts an order;
 *  - show_countdown / pickup_later / late_ring: what the customer sees, whether
 *    they may pick a later pickup time, and a ring when an order runs late;
 *  - orders.prep_minutes / ready_by: the time the shop promised on accepting;
 *  - orders.pickup_at: the pickup time the customer asked for.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('business_service_settings', 'layout')) {
            Schema::table('business_service_settings', function (Blueprint $table): void {
                $table->string('layout', 12)->default('tables');
                $table->unsignedSmallInteger('prep_minutes')->default(15);
                $table->boolean('show_countdown')->default(true);
                $table->boolean('pickup_later')->default(true);
                $table->boolean('late_ring')->default(true);
            });
        }
        if (! Schema::hasColumn('orders', 'ready_by')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->unsignedSmallInteger('prep_minutes')->nullable();
                $table->timestamp('ready_by')->nullable();
                $table->timestamp('pickup_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'ready_by')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropColumn(['prep_minutes', 'ready_by', 'pickup_at']);
            });
        }
        if (Schema::hasColumn('business_service_settings', 'layout')) {
            Schema::table('business_service_settings', function (Blueprint $table): void {
                $table->dropColumn(['layout', 'prep_minutes', 'show_countdown', 'pickup_later', 'late_ring']);
            });
        }
    }
};
