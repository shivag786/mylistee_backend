<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order WhatsApp messages paid from the shop's WhatsApp balance, and Listee Pay
 * for cake advances:
 *  - business_categories.whatsapp_orders: the admin's switch per category
 *    (on for Bakery to start);
 *  - business_pos_settings.wa_order_alerts / wa_customer_updates: the shop's
 *    own switches (new online order to me; cake steps to the customer);
 *  - business_cake_settings.advance_via: listee (online through Listee Pay) or
 *    shop (the old way: the shop takes the advance itself);
 *  - payments.fee_amount: the Listee Pay fee + GST inside a payment;
 *  - cake_orders.edited_at: the customer changed the order.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('business_categories', 'whatsapp_orders')) {
            Schema::table('business_categories', function (Blueprint $table): void {
                $table->boolean('whatsapp_orders')->default(false)->after('custom_cakes');
            });
            DB::table('business_categories')->where('slug', 'bakery')->update(['whatsapp_orders' => true]);
        }
        if (! Schema::hasColumn('business_pos_settings', 'wa_order_alerts')) {
            Schema::table('business_pos_settings', function (Blueprint $table): void {
                $table->boolean('wa_order_alerts')->default(true);
                $table->boolean('wa_customer_updates')->default(true);
            });
        }
        if (! Schema::hasColumn('business_cake_settings', 'advance_via')) {
            Schema::table('business_cake_settings', function (Blueprint $table): void {
                $table->string('advance_via', 8)->default('listee')->after('advance_mode');
            });
        }
        if (! Schema::hasColumn('payments', 'fee_amount')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->decimal('fee_amount', 10, 2)->default(0)->after('amount');
            });
        }
        if (! Schema::hasColumn('cake_orders', 'edited_at')) {
            Schema::table('cake_orders', function (Blueprint $table): void {
                $table->timestamp('edited_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('cake_orders', fn (Blueprint $t) => $t->dropColumn('edited_at'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('fee_amount'));
        Schema::table('business_cake_settings', fn (Blueprint $t) => $t->dropColumn('advance_via'));
        Schema::table('business_pos_settings', fn (Blueprint $t) => $t->dropColumn(['wa_order_alerts', 'wa_customer_updates']));
        Schema::table('business_categories', fn (Blueprint $t) => $t->dropColumn('whatsapp_orders'));
    }
};
