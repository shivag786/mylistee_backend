<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A turn of the wheel by anyone, signed in or not: the box it ends in is opened after sign-in. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spin_boxes', function (Blueprint $table): void {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('kind', 16)->nullable(); // null = still turning; prize | coins
            $table->foreignId('offer_id')->nullable()->constrained('offers')->nullOnDelete();
            $table->unsignedTinyInteger('agains')->default(0);
            $table->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spin_boxes');
    }
};
