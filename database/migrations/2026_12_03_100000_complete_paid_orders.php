<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Paying an order now completes it. Orders already sitting at "paid" (waiting
 * for the old Complete button) are completed the same way: completed_at =
 * paid_at, which also keeps any still being made on the kitchen screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')
            ->where('status', 'paid')
            ->update(['status' => 'completed', 'completed_at' => DB::raw('COALESCE(paid_at, updated_at)')]);
    }

    public function down(): void
    {
        // Not reversible: a completed order can't be told apart from one paid before.
    }
};
