<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a won prize normally costs and what the winner pays, as it was on the day. Null = not a prize on something priced. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rewards', function (Blueprint $table): void {
            $table->decimal('normal_price', 10, 2)->nullable();
            $table->decimal('pay_price', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rewards', fn (Blueprint $table) => $table->dropColumn(['normal_price', 'pay_price']));
    }
};
