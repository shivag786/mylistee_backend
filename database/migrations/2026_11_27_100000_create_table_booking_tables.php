<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Table booking from home: a shop's areas (café floor, rooftop, garden…),
 * its tables placed on a floor plan, the shop's own booking rules, and the
 * bookings themselves. The advance (when the shop asks for one) goes through
 * the existing payments table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_areas', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 60);
            // indoor | rooftop | garden | hall | private | terrace — picks the look.
            $table->string('kind', 20)->default('indoor');
            // Floor plan canvas in grid units (1 unit ≈ 1 metre).
            $table->unsignedSmallInteger('width')->default(12);
            $table->unsignedSmallInteger('height')->default(8);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['business_id', 'active']);
        });

        Schema::table('business_tables', function (Blueprint $table): void {
            $table->foreignId('area_id')->nullable()->after('business_id')->constrained('business_areas')->nullOnDelete();
            // round | square | rect | booth | couple
            $table->string('shape', 16)->default('square')->after('capacity');
            $table->decimal('pos_x', 6, 2)->nullable()->after('shape');
            $table->decimal('pos_y', 6, 2)->nullable()->after('pos_x');
            $table->smallInteger('rotation')->default(0)->after('pos_y');
            // e.g. ["window", "view", "couple", "private"]
            $table->json('tags')->nullable()->after('rotation');
            $table->boolean('bookable')->default(true)->after('tags');
        });

        Schema::create('business_booking_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // The shop decides: confirm every booking itself, or let them confirm instantly.
            $table->boolean('auto_confirm')->default(true);
            $table->unsignedSmallInteger('slot_minutes')->default(30);
            $table->unsignedSmallInteger('duration_minutes')->default(90);
            $table->unsignedSmallInteger('min_notice_minutes')->default(60);
            $table->unsignedSmallInteger('max_days_ahead')->default(30);
            $table->unsignedSmallInteger('max_guests')->default(20);
            // none | per_guest | fixed | addons
            $table->string('advance_mode', 16)->default('none');
            $table->decimal('advance_amount', 10, 2)->default(0);
            // Free cancellation until this many hours before; later keeps the advance.
            $table->unsignedSmallInteger('cancel_hours')->default(3);
            // An unpaid advance holds the table this long.
            $table->unsignedSmallInteger('hold_minutes')->default(15);
            $table->time('open_time')->nullable();
            $table->time('close_time')->nullable();
            // [{name, price, emoji}] — cake, decoration, flowers…
            $table->json('addons')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('table_bookings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('code', 8)->index();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('area_id')->nullable()->constrained('business_areas')->nullOnDelete();
            $table->string('name', 100);
            $table->string('phone', 20)->nullable();
            $table->unsignedSmallInteger('guests');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            // birthday | anniversary | date | family | office | other
            $table->string('occasion', 20)->nullable();
            $table->string('occasion_note', 120)->nullable();
            $table->json('addons')->nullable();
            $table->decimal('addons_total', 10, 2)->default(0);
            $table->text('request')->nullable();
            // pending | confirmed | declined | cancelled | seated | completed | no_show
            $table->string('status', 16)->default('pending');
            $table->decimal('advance_amount', 10, 2)->default(0);
            // none | due | paid | refunded | kept
            $table->string('advance_status', 12)->default('none');
            // app | web | phone | walkin
            $table->string('source', 12)->default('web');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 200)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'starts_at']);
            $table->index(['customer_id', 'starts_at']);
        });

        Schema::create('table_booking_tables', function (Blueprint $table): void {
            $table->foreignId('table_booking_id')->constrained('table_bookings')->cascadeOnDelete();
            $table->foreignId('business_table_id')->constrained('business_tables')->cascadeOnDelete();
            $table->primary(['table_booking_id', 'business_table_id']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('table_booking_id')->nullable()->after('order_id')->constrained('table_bookings')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('table_booking_id');
        });
        Schema::dropIfExists('table_booking_tables');
        Schema::dropIfExists('table_bookings');
        Schema::dropIfExists('business_booking_settings');
        Schema::table('business_tables', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('area_id');
            $table->dropColumn(['shape', 'pos_x', 'pos_y', 'rotation', 'tags', 'bookable']);
        });
        Schema::dropIfExists('business_areas');
    }
};
