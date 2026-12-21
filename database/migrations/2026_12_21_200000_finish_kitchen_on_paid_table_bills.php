<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table bills already paid (completed) whose kitchen ticket was never marked
 * ready: the food was eaten, so the ticket is done (ready at the payment).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Ready one second before the payment, so the kitchen's "ready" list skips it.
        $rows = DB::table('orders')
            ->where('status', 'completed')
            ->whereNotNull('table_id')
            ->whereIn('kitchen_status', ['queued', 'preparing'])
            ->get(['id', 'paid_at', 'completed_at']);
        foreach ($rows as $o) {
            $at = $o->paid_at ?? $o->completed_at;
            DB::table('orders')->where('id', $o->id)->update([
                'kitchen_status' => 'ready',
                'ready_at' => $at ? \Illuminate\Support\Carbon::parse($at)->subSecond() : null,
                'kitchen_changes' => null,
                'kitchen_updated_at' => null,
            ]);
        }
    }

    public function down(): void
    {
        // Data fix: nothing to undo.
    }
};
