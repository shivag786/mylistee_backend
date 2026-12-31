<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A dish in a combo can be one of its sizes ("Momos, Half"), and the same dish
 * can be there twice in two sizes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('combo_items', function (Blueprint $table): void {
            $table->string('variant_id', 16)->nullable()->after('product_id');
        });
        // The new key first: MySQL keeps the combo_id foreign key on one of them.
        Schema::table('combo_items', function (Blueprint $table): void {
            $table->unique(['combo_id', 'product_id', 'variant_id']);
        });
        Schema::table('combo_items', function (Blueprint $table): void {
            $table->dropUnique(['combo_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::table('combo_items', function (Blueprint $table): void {
            $table->index('combo_id');
        });
        Schema::table('combo_items', function (Blueprint $table): void {
            $table->dropUnique(['combo_id', 'product_id', 'variant_id']);
            $table->dropColumn('variant_id');
        });
    }
};
