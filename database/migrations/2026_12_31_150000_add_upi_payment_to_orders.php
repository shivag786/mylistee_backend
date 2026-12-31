<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pay the shop's own UPI from the order: what was asked, and the shop's word on
 * whether it came. Plus the shop's switches for it, and for how long a second
 * order joins the first bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // waiting (the shop has to check its bank) · received · missing
            $table->string('upi_state', 10)->nullable()->after('payment_choice');
            $table->decimal('upi_amount', 10, 2)->default(0)->after('upi_state');
            $table->decimal('upi_paid', 10, 2)->default(0)->after('upi_amount');
            $table->timestamp('upi_asked_at')->nullable()->after('upi_paid');
            $table->timestamp('upi_checked_at')->nullable()->after('upi_asked_at');
            $table->foreignId('upi_checked_by')->nullable()->after('upi_checked_at')->constrained('users')->nullOnDelete();
            $table->index(['business_id', 'upi_state']);
        });
        Schema::table('business_service_settings', function (Blueprint $table): void {
            $table->boolean('upi_enabled')->default(false)->after('cod_enabled');
            $table->boolean('upi_auto_paid')->default(false)->after('upi_enabled');
            // Null: the usual time (config orders.repeat). 0: always a new bill.
            $table->unsignedSmallInteger('repeat_minutes')->nullable()->after('upi_auto_paid');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // The foreign keys first: MySQL may lean on this index for business_id.
            $table->index('business_id', 'orders_business_id_back');
            $table->dropConstrainedForeignId('upi_checked_by');
            $table->dropIndex(['business_id', 'upi_state']);
            $table->dropColumn(['upi_state', 'upi_amount', 'upi_paid', 'upi_asked_at', 'upi_checked_at']);
        });
        Schema::table('business_service_settings', function (Blueprint $table): void {
            $table->dropColumn(['upi_enabled', 'upi_auto_paid', 'repeat_minutes']);
        });
    }
};
