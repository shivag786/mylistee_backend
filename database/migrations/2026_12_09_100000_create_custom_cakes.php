<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom cakes: a shop's own cake rules and rates, its design gallery, and the
 * cake orders customers send (with reference photos). The admin decides per
 * category whether the module shows at all (on for every category to start).
 * An online advance goes through the existing payments table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_categories', function (Blueprint $table): void {
            $table->boolean('custom_cakes')->default(true)->after('business_type');
        });

        Schema::create('business_cake_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // [{name, price (per kg), on}]
            $table->json('flavours')->nullable();
            // [0.5, 1, 1.5 …] kg the shop makes
            $table->json('weights')->nullable();
            $table->boolean('eggless')->default(true);
            $table->decimal('eggless_extra', 8, 2)->default(50); // per kg
            // [{name, price, perKg, slow, on}]
            $table->json('styles')->nullable();
            // [{name, price, on}]
            $table->json('shapes')->nullable();
            $table->json('extras')->nullable();
            $table->unsignedSmallInteger('lead_hours')->default(24);
            // Fondant, photo and tier cakes take longer.
            $table->unsignedSmallInteger('slow_lead_hours')->default(48);
            $table->unsignedSmallInteger('max_per_day')->default(15);
            $table->unsignedSmallInteger('max_days_ahead')->default(30);
            // ["2026-12-25", …] the shop takes no cake orders on these days
            $table->json('closed_dates')->nullable();
            // ["10:00-12:00", …] pickup / delivery windows
            $table->json('slots')->nullable();
            $table->unsignedSmallInteger('cancel_hours')->default(24);
            // none | half | full
            $table->string('advance_mode', 8)->default('half');
            $table->boolean('pickup')->default(true);
            $table->boolean('delivery')->default(false);
            $table->decimal('delivery_fee', 8, 2)->default(40);
            $table->boolean('midnight')->default(false);
            $table->decimal('midnight_fee', 8, 2)->default(150);
            // auto = price shown straight away; quote = the shop sends the price
            $table->string('price_mode', 8)->default('auto');
            $table->unsignedSmallInteger('message_max')->default(40);
            $table->string('note', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('cake_designs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('image_path')->nullable();
            $table->string('thumb_path')->nullable();
            // birthday | kids | anniversary | wedding | festival | office | other
            $table->json('occasions')->nullable();
            // girl | boy | woman | man | couple | anyone
            $table->json('for_whom')->nullable();
            // Decoration charge on top of flavour × weight.
            $table->decimal('extra', 8, 2)->default(0);
            $table->decimal('min_weight', 4, 2)->default(1);
            $table->string('style', 40)->nullable();
            $table->string('shape', 40)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['business_id', 'active']);
        });

        Schema::create('cake_orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('number');
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('design_id')->nullable()->constrained('cake_designs')->nullOnDelete();
            $table->string('design_name', 60)->nullable();
            $table->string('name', 100);
            $table->string('phone', 20)->nullable();
            $table->string('occasion', 20)->nullable();
            $table->string('for_whom', 12)->nullable();
            $table->unsignedTinyInteger('age')->nullable();
            $table->string('flavour', 60);
            $table->decimal('weight', 4, 2);
            $table->boolean('eggless')->default(false);
            $table->string('style', 40)->nullable();
            $table->string('shape', 40)->nullable();
            // [{name, price, qty}]
            $table->json('extras')->nullable();
            $table->string('message', 80)->nullable();
            // Photo printed on the cake (edible print).
            $table->string('print_photo_path')->nullable();
            // [{path, thumb}] up to 3 photos of the cake the customer wants
            $table->json('photos')->nullable();
            $table->text('note')->nullable();
            // pickup | delivery | midnight
            $table->string('fulfilment', 10)->default('pickup');
            $table->string('address', 400)->nullable();
            $table->date('due_date');
            $table->string('slot', 11);
            $table->dateTime('due_at');
            // [{label, amount}] how the price was worked out
            $table->json('breakdown')->nullable();
            $table->decimal('estimate', 10, 2)->default(0);
            $table->decimal('price', 10, 2)->nullable();
            $table->decimal('delivery_fee', 8, 2)->default(0);
            // The shop changed the price; the customer has to agree.
            $table->boolean('price_changed')->default(false);
            $table->decimal('advance_amount', 10, 2)->default(0);
            // none | due | paid | refunded | kept
            $table->string('advance_status', 10)->default('none');
            // online | cash | upi | card
            $table->string('advance_method', 8)->nullable();
            $table->string('balance_method', 8)->nullable();
            // requested | accepted | confirmed | making | ready | completed | declined | cancelled
            $table->string('status', 12)->default('requested');
            $table->string('reason', 200)->nullable();
            $table->string('finished_photo_path')->nullable();
            $table->string('finished_thumb_path')->nullable();
            // approved | change
            $table->string('reaction', 8)->nullable();
            $table->string('change_note', 300)->nullable();
            // app | web
            $table->string('source', 6)->default('web');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'due_date']);
            $table->index(['business_id', 'status']);
            $table->index(['customer_id', 'due_date']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('cake_order_id')->nullable()->after('table_booking_id')->constrained('cake_orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cake_order_id');
        });
        Schema::dropIfExists('cake_orders');
        Schema::dropIfExists('cake_designs');
        Schema::dropIfExists('business_cake_settings');
        Schema::table('business_categories', function (Blueprint $table): void {
            $table->dropColumn('custom_cakes');
        });
    }
};
