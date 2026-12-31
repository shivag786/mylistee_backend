<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owners' PINs are no longer kept readable: the hash in `pin` is all sign-in
 * needs, and an admin resets a forgotten PIN instead of reading it. The column
 * goes, so nothing can start filling it again. Rolling back brings the column
 * back empty -- the PINs themselves are gone for good, which is the point.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('pin_plain'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('pin_plain')->nullable()->after('pin'));
    }
};
