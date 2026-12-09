<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Razorpay Route: each shop's own linked account, so a customer's online
 * payment goes straight to the shop's bank and only Listee's share stays with
 * Listee. Plus two cake changes: a quick "photo + note" order (no flavour or
 * size needed) and paying the balance online.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_payout_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            // Razorpay ids: acc_…, sth_…, acc_prd_…
            $table->string('account_id', 40)->nullable()->index();
            $table->string('stakeholder_id', 40)->nullable();
            $table->string('product_id', 40)->nullable()->index();
            // draft | requested | under_review | needs_clarification | activated | suspended
            $table->string('status', 24)->default('draft');
            $table->string('legal_name', 200);
            $table->string('business_type', 30);
            $table->string('subcategory', 40)->default('restaurant');
            $table->string('contact_name', 120);
            $table->string('email', 150);
            $table->string('phone', 20);
            $table->string('street', 200);
            $table->string('city', 100);
            $table->string('state', 40);
            $table->string('postal_code', 6);
            // Only what the shop needs to recognise its account — never the full number.
            $table->string('pan_last4', 4)->nullable();
            $table->string('bank_last4', 4)->nullable();
            $table->string('ifsc', 11)->nullable();
            $table->string('beneficiary_name', 120)->nullable();
            // What Razorpay still needs: [{field, reason, url}]
            $table->json('requirements')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
        });

        Schema::table('payments', function (Blueprint $table): void {
            // The shop's share of a customer's payment, sent with Route.
            $table->string('transfer_id', 40)->nullable()->after('gateway_signature')->index();
            // waiting (shop not ready) | pending | processed | failed | reversed
            $table->string('transfer_status', 12)->nullable()->after('transfer_id');
            $table->decimal('transfer_amount', 10, 2)->nullable()->after('transfer_status');
            $table->boolean('transfer_on_hold')->default(false)->after('transfer_amount');
            $table->string('transfer_error', 300)->nullable()->after('transfer_on_hold');
            $table->timestamp('transferred_at')->nullable()->after('transfer_error');
        });

        Schema::table('cake_orders', function (Blueprint $table): void {
            // design (the six steps) | quick (photo + note)
            $table->string('kind', 6)->default('design')->after('number');
            $table->unsignedSmallInteger('people')->nullable()->after('weight');
            $table->timestamp('balance_paid_at')->nullable()->after('balance_method');
        });
        Schema::table('cake_orders', function (Blueprint $table): void {
            $table->string('flavour', 60)->nullable()->change();
            $table->decimal('weight', 4, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('cake_orders', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'people', 'balance_paid_at']);
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['transfer_id']);
            $table->dropColumn(['transfer_id', 'transfer_status', 'transfer_amount', 'transfer_on_hold', 'transfer_error', 'transferred_at']);
        });
        Schema::dropIfExists('business_payout_accounts');
    }
};
