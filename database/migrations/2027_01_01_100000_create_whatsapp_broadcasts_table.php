<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Listee's own WhatsApp greetings to all customers or all shops, one row per send. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_broadcasts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            // For people without a name.
            $table->foreignId('plain_template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            // customers | shops
            $table->string('audience', 16);
            $table->unsignedInteger('recipients')->default(0);
            // What the admin was told it would cost (₹, GST included).
            $table->decimal('estimated_cost', 10, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_broadcasts');
    }
};
