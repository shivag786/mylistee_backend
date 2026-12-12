<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shops pay for their own WhatsApp messages (bill, payment request, offers)
 * from a WhatsApp balance they recharge with Listee's Razorpay.
 *
 *  - businesses.whatsapp_balance: the shop's ₹ balance (the ledger below is
 *    the history; this column is what a send checks and takes from).
 *  - whatsapp_shop_entries: every recharge, charge, refund and admin credit.
 *  - whatsapp_packs: recharge packs the admin sells (pay ₹price, get ₹credit).
 *  - whatsapp_messages.order_id / shop_charge: which order a message was for
 *    and what the shop paid for it (refunded if Meta could not deliver).
 *  - business_pos_settings.bill_print: print the bill at the final bill.
 *
 * All additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('businesses', 'whatsapp_balance')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->decimal('whatsapp_balance', 10, 2)->default(0);
            });
        }

        if (! Schema::hasColumn('business_pos_settings', 'bill_print')) {
            Schema::table('business_pos_settings', function (Blueprint $table) {
                $table->boolean('bill_print')->default(true);
            });
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('whatsapp_messages', 'order_id')) {
                $table->unsignedBigInteger('order_id')->nullable()->index();
            }
            if (! Schema::hasColumn('whatsapp_messages', 'shop_charge')) {
                $table->decimal('shop_charge', 8, 2)->default(0);
            }
        });

        if (! Schema::hasTable('whatsapp_shop_entries')) {
            Schema::create('whatsapp_shop_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained()->cascadeOnDelete();
                // + recharge / refund / credit, − charge.
                $table->decimal('amount', 10, 2);
                $table->decimal('balance_after', 10, 2);
                $table->string('kind', 16); // recharge | charge | refund | credit | adjust
                $table->unsignedBigInteger('message_id')->nullable()->index();
                $table->unsignedBigInteger('payment_id')->nullable()->index();
                $table->string('note', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['business_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('whatsapp_packs')) {
            Schema::create('whatsapp_packs', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('name', 60);
                $table->decimal('price', 10, 2);   // what the shop pays
                $table->decimal('credit', 10, 2);  // what lands in its WhatsApp balance
                $table->string('tag', 30)->nullable(); // "Popular", "Best value"
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_packs');
        Schema::dropIfExists('whatsapp_shop_entries');
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn(['order_id', 'shop_charge']);
        });
        Schema::table('business_pos_settings', function (Blueprint $table) {
            $table->dropColumn('bill_print');
        });
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('whatsapp_balance');
        });
    }
};
