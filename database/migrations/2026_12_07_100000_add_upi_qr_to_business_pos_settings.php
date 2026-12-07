<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's own UPI ID, so an unpaid bill can carry a UPI QR the customer
 * scans to pay the shop directly (no gateway, no fee). The QR is made from
 * the UPI ID on the device that prints; nothing but these settings is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->string('upi_id', 100)->nullable()->after('bill_footer');
            // Name the customer's UPI app shows; the shop's name when empty.
            $table->string('upi_name', 60)->nullable()->after('upi_id');
            $table->boolean('upi_qr_on_bill')->default(false)->after('upi_name');
            // Put the bill total in the QR, so the customer can't pay a wrong amount.
            $table->boolean('upi_qr_with_amount')->default(true)->after('upi_qr_on_bill');
        });
    }

    public function down(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->dropColumn(['upi_id', 'upi_name', 'upi_qr_on_bill', 'upi_qr_with_amount']);
        });
    }
};
