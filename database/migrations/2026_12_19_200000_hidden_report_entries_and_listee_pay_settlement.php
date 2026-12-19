<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Entries a shop hid from Reports & history: kept, just left out of the
 *    list, the totals and the PDF / Excel until shown again.
 * 2. Listee Pay settlement: whether a customer's online payment has reached
 *    the shop's bank. Marked by the admin for now; Razorpay Route will set
 *    it on its own later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hidden_report_entries')) {
            Schema::create('hidden_report_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained()->cascadeOnDelete();
                // order | cash | khata
                $table->string('entry_type', 10);
                $table->unsignedBigInteger('entry_id');
                $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['entry_type', 'entry_id']);
                $table->index(['business_id', 'entry_type']);
            });
        }

        if (! Schema::hasColumn('payments', 'settlement_status')) {
            Schema::table('payments', function (Blueprint $table) {
                // null = not settled yet (pending); 'settled' once in the shop's bank.
                $table->string('settlement_status', 12)->nullable()->after('transferred_at');
                $table->timestamp('settled_at')->nullable()->after('settlement_status');
                $table->string('settlement_ref', 80)->nullable()->after('settled_at');
                $table->foreignId('settled_by')->nullable()->after('settlement_ref')->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hidden_report_entries');
        if (Schema::hasColumn('payments', 'settlement_status')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('settled_by');
                $table->dropColumn(['settlement_status', 'settled_at', 'settlement_ref']);
            });
        }
    }
};
