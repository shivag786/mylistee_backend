<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen ticket (KOT) per order type, for the whole shop: print one for
 * dine-in bills, for pickup / takeaway / delivery bills, or not. Null means
 * the shop has not chosen yet, so each device keeps its old KOT switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->boolean('kot_dine_in')->nullable()->after('bill_print');
            $table->boolean('kot_pickup')->nullable()->after('kot_dine_in');
        });
    }

    public function down(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->dropColumn(['kot_dine_in', 'kot_pickup']);
        });
    }
};
