<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Next-visit offer on WhatsApp after every POS bill, and utility credits.
 *
 *  - shop_next_visit_offers: the shop's own next-visit offer (discount, how
 *    many days it stays valid) and its WhatsApp on/off switch.
 *  - coupons.source_order_id: the bill a next-visit code was given for, so
 *    one bill never mints two codes.
 *  - businesses.whatsapp_credits: utility message credits bought in packs
 *    (one bill or next-visit message = one credit).
 *  - whatsapp_packs.kind / credits: a pack adds ₹ balance or utility credits.
 *  - whatsapp_messages.shop_credits: credits a message took (given back if
 *    it did not go).
 *  - whatsapp_shop_entries.unit: inr or credit.
 *
 * All additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shop_next_visit_offers')) {
            Schema::create('shop_next_visit_offers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->unique()->constrained()->cascadeOnDelete();
                $table->boolean('active')->default(false); // send on WhatsApp after each bill
                $table->string('discount_type', 8)->default('percent'); // percent | flat
                $table->decimal('value', 10, 2)->default(10);
                $table->decimal('max_off', 10, 2)->nullable();
                $table->decimal('min_bill', 10, 2)->nullable();   // to use the code
                $table->decimal('min_order', 10, 2)->nullable();  // bill needed to earn it
                $table->unsignedSmallInteger('valid_days')->default(15);
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('coupons', 'source_order_id')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->unsignedBigInteger('source_order_id')->nullable()->index();
                $table->string('phone', 20)->nullable();
            });
        }

        if (! Schema::hasColumn('businesses', 'whatsapp_credits')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->unsignedInteger('whatsapp_credits')->default(0);
            });
        }

        Schema::table('whatsapp_packs', function (Blueprint $table) {
            if (! Schema::hasColumn('whatsapp_packs', 'kind')) {
                $table->string('kind', 12)->default('balance'); // balance | utility
            }
            if (! Schema::hasColumn('whatsapp_packs', 'credits')) {
                $table->unsignedInteger('credits')->nullable();
            }
        });

        if (! Schema::hasColumn('whatsapp_messages', 'shop_credits')) {
            Schema::table('whatsapp_messages', function (Blueprint $table) {
                $table->unsignedTinyInteger('shop_credits')->default(0);
            });
        }

        if (! Schema::hasColumn('whatsapp_shop_entries', 'unit')) {
            Schema::table('whatsapp_shop_entries', function (Blueprint $table) {
                $table->string('unit', 8)->default('inr');
            });
        }
    }

    public function down(): void
    {
        Schema::table('whatsapp_shop_entries', fn (Blueprint $t) => $t->dropColumn('unit'));
        Schema::table('whatsapp_messages', fn (Blueprint $t) => $t->dropColumn('shop_credits'));
        Schema::table('whatsapp_packs', fn (Blueprint $t) => $t->dropColumn(['kind', 'credits']));
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn('whatsapp_credits'));
        Schema::table('coupons', function (Blueprint $t) {
            $t->dropIndex(['source_order_id']);
            $t->dropColumn(['source_order_id', 'phone']);
        });
        Schema::dropIfExists('shop_next_visit_offers');
    }
};
