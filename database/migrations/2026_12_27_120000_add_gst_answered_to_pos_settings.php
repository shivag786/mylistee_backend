<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the shop has said if it has a GST number. Off means "not asked yet",
 * so the setup list can ask once and stay quiet after a "No".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('business_pos_settings', 'gst_answered')) {
            return;
        }
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->boolean('gst_answered')->default(false)->after('gst_enabled');
        });
        DB::table('business_pos_settings')->where('gst_enabled', true)->update(['gst_answered' => true]);
    }

    public function down(): void
    {
        Schema::table('business_pos_settings', function (Blueprint $table): void {
            $table->dropColumn('gst_answered');
        });
    }
};
