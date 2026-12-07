<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Raw material stock: what the kitchen buys (rice, paneer, oil), each dish's
 * recipe (how much of each one plate uses, per size when sizes differ), and
 * a ledger of every change — purchases, sales, wastage, counts. A sale takes
 * its recipe off the stock; a cancellation puts exactly that back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raw_materials', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 80);
            // Stock is kept in this unit: kg, g, l, ml, pcs or pack.
            $table->string('unit', 8);
            // May go below zero: a sale is never refused for raw stock.
            $table->decimal('stock_qty', 14, 4)->default(0);
            // Alert when stock falls to this (null = no alert).
            $table->decimal('low_stock_at', 14, 4)->nullable();
            // Average cost of one unit, from purchases.
            $table->decimal('cost_per_unit', 12, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['business_id', 'name']);
        });

        Schema::create('recipe_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->cascadeOnDelete();
            // The product's size id (options.variants[].id); null = the dish's
            // own recipe, used for every size that has none of its own.
            $table->string('variant_id', 32)->nullable();
            // In the material's unit, for one plate.
            $table->decimal('quantity', 14, 4);
            $table->timestamps();

            $table->index(['product_id', 'variant_id']);
        });

        Schema::create('raw_material_movements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->cascadeOnDelete();
            // opening, purchase, sale, return, wastage, adjust
            $table->string('type', 16);
            // In the material's unit: + came in, - went out.
            $table->decimal('quantity', 14, 4);
            $table->decimal('balance_after', 14, 4);
            // Purchases: what was paid in all, and to whom.
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('supplier', 80)->nullable();
            // The average cost before this purchase, so undoing it puts that back.
            $table->decimal('prev_cost_per_unit', 12, 4)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['business_id', 'created_at']);
            $table->index(['raw_material_id', 'created_at']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            // {raw_material_id: quantity} this order took from raw stock.
            $table->json('raw_deducted')->nullable()->after('stock_deducted');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            // {raw_material_id: quantity} one unit of this line uses, fixed when
            // it was ordered, so a later recipe change can't skew a give-back.
            $table->json('raw_per_unit')->nullable()->after('options');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('raw_per_unit');
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('raw_deducted');
        });
        Schema::dropIfExists('raw_material_movements');
        Schema::dropIfExists('recipe_items');
        Schema::dropIfExists('raw_materials');
    }
};
