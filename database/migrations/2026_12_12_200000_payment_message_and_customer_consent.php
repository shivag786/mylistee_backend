<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's "payment message on WhatsApp" choice (off / button / auto) and,
 * in the customer book, whether the customer agreed to get offers on WhatsApp.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('business_pos_settings', 'pay_message')) {
            Schema::table('business_pos_settings', function (Blueprint $table) {
                $table->string('pay_message', 10)->default('off');
            });
        }
        if (! Schema::hasColumn('shop_customers', 'whatsapp_ok')) {
            Schema::table('shop_customers', function (Blueprint $table) {
                $table->boolean('whatsapp_ok')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_pos_settings', 'pay_message')) {
            Schema::table('business_pos_settings', fn (Blueprint $table) => $table->dropColumn('pay_message'));
        }
        if (Schema::hasColumn('shop_customers', 'whatsapp_ok')) {
            Schema::table('shop_customers', fn (Blueprint $table) => $table->dropColumn('whatsapp_ok'));
        }
    }
};
