<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS, Dec 2026:
 *  - orders.payment_split: how a bill paid at the counter was split between
 *    cash / UPI / card / khata, e.g. [{"method":"cod","amount":300},{"method":"upi","amount":200}].
 *    Null when one method paid it all (payment_method says which).
 *  - orders.merged_into_id: a bill whose items moved into another table's bill.
 *  - order_items.note: a note for the kitchen on one dish ("less spicy", "Jain").
 *  - khata_entries: a shop's udhaar book, by customer mobile. `credit` = the
 *    customer owes more (a bill put on khata), `payment` = they paid some back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'payment_split')) {
                $table->json('payment_split')->nullable()->after('payment_method');
            }
            if (! Schema::hasColumn('orders', 'merged_into_id')) {
                $table->unsignedBigInteger('merged_into_id')->nullable()->after('cancel_reason');
                $table->index('merged_into_id');
            }
        });

        Schema::table('order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('order_items', 'note')) {
                $table->string('note', 120)->nullable()->after('options');
            }
        });

        if (! Schema::hasTable('khata_entries')) {
            Schema::create('khata_entries', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->string('phone', 15);
                $table->string('name', 80)->nullable();
                $table->string('type', 10); // credit | payment
                $table->decimal('amount', 10, 2);
                // How a payment came in: cod (cash) / upi / card.
                $table->string('method', 10)->nullable();
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->unsignedBigInteger('cash_movement_id')->nullable();
                $table->string('note', 160)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['business_id', 'phone']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('khata_entries');
        Schema::table('order_items', function (Blueprint $table) {
            if (Schema::hasColumn('order_items', 'note')) {
                $table->dropColumn('note');
            }
        });
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'merged_into_id')) {
                $table->dropIndex(['merged_into_id']);
                $table->dropColumn('merged_into_id');
            }
            if (Schema::hasColumn('orders', 'payment_split')) {
                $table->dropColumn('payment_split');
            }
        });
    }
};
