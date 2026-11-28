<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menu-only start for new shops, and Pay online off by default:
 *
 * - businesses.ordering_approved: customers can order on Listee only once the
 *   admin approves it. New shops start false (menu visible, ordering off);
 *   every shop already on Listee keeps ordering (true).
 * - online_pay_hidden: switched on for every shop now (counter pay only); the
 *   admin turns Pay online on per shop. New shops start hidden too (model default).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->boolean('ordering_approved')->default(true);
        });

        if (Schema::hasColumn('businesses', 'online_pay_hidden')) {
            DB::table('businesses')->update(['online_pay_hidden' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropColumn('ordering_approved');
        });
    }
};
