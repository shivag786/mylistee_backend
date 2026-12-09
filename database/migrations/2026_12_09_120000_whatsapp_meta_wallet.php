<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp straight through Meta's Cloud API, with a prepaid wallet:
 *  - whatsapp_messages gains Meta's message id (wamid), what Meta billed it as
 *    (category, billable) and its cost in ₹ — the wallet's spend is the sum of
 *    these costs. `ref` stops the same order update going out twice.
 *  - whatsapp_contacts: when each number last wrote to us. For 24 hours after
 *    that, utility messages to it are free (Meta's customer service window).
 *  - whatsapp_wallet_entries: money the admin added to Meta (or a correction).
 *    Balance = sum of entries − sum of message costs.
 *
 * All additive; nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('wamid', 128)->nullable()->after('interakt_message_id')->index();
            $table->string('category', 20)->nullable()->after('wamid');
            $table->boolean('billable')->nullable()->after('category');
            $table->decimal('cost', 10, 4)->default(0)->after('billable');
            $table->string('ref', 80)->nullable()->after('cost')->index();
        });

        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('name', 120)->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_wallet_entries', function (Blueprint $table) {
            $table->id();
            // + money added at Meta, or ± a correction to match Meta's Billing.
            $table->decimal('amount', 12, 2);
            $table->string('kind', 20); // topup | adjust
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_wallet_entries');
        Schema::dropIfExists('whatsapp_contacts');
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(['wamid']);
            $table->dropIndex(['ref']);
            $table->dropColumn(['wamid', 'category', 'billable', 'cost', 'ref']);
        });
    }
};
