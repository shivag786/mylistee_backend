<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp offers a shop fills in and keeps, to send now or once the message
 * is approved by WhatsApp.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_offer_drafts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            // The message kind: a template name, e.g. listee_new_arrival.
            $table->string('kind', 100);
            $table->json('values')->nullable();
            $table->string('audience', 20)->default('everyone');
            $table->json('phones')->nullable();
            $table->unsignedInteger('times_sent')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_offer_drafts');
    }
};
