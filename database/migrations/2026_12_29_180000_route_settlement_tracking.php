<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Razorpay Route tells when a shop's share reaches its bank: the settlement
 * it went in, when it was last checked, and what Razorpay charged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('transfer_settlement_id', 40)->nullable()->after('transferred_at')->index();
            $table->timestamp('transfer_checked_at')->nullable()->after('transfer_settlement_id');
            // Razorpay's own charge on the payment, GST included.
            $table->decimal('gateway_charge', 10, 2)->nullable()->after('fee_amount');
            // And on sending the shop its share.
            $table->decimal('transfer_charge', 10, 2)->nullable()->after('gateway_charge');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['transfer_settlement_id']);
            $table->dropColumn(['transfer_settlement_id', 'transfer_checked_at', 'gateway_charge', 'transfer_charge']);
        });
    }
};
