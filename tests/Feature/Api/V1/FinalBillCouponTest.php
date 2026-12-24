<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The final bill: the customer's own coupons at this shop, one discount at a time. */
class FinalBillCouponTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '9876500011';

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** @return array{0: User, 1: Business, 2: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);

        return [$owner, $business, Product::factory()->create(['business_id' => $business->id, 'selling_price' => 250])];
    }

    private function coupon(Business $business, array $extra = []): Coupon
    {
        return Coupon::create($extra + [
            'business_id' => $business->id, 'code' => 'NEXT'.fake()->unique()->numerify('#####'), 'title' => 'Next visit offer', 'kind' => Coupon::KIND_COMEBACK,
            'discount_type' => 'flat', 'value' => 100, 'per_customer_limit' => 1, 'usage_limit' => 1, 'phone' => self::PHONE,
            'expires_at' => now()->addDays(5),
        ]);
    }

    /** A counter bill of 500. */
    private function bill(User $owner, Product $product, array $extra = []): string
    {
        return $this->as($owner)->postJson('/api/v1/business/orders', ['items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]]] + $extra)
            ->assertCreated()->json('data.id');
    }

    private function look(User $owner, string $order, ?string $phone = self::PHONE): array
    {
        return $this->as($owner)->postJson('/api/v1/business/final-bill/customer', array_filter(['phone' => $phone, 'order' => $order]))->assertOk()->json('data');
    }

    private function edit(User $owner, string $order, array $changes)
    {
        return $this->as($owner)->patchJson("/api/v1/business/orders/{$order}", $changes);
    }

    public function test_only_this_customers_coupons_at_this_shop_show_with_why_some_do_not_work(): void
    {
        [$owner, $business, $product] = $this->shop();
        [, $otherShop] = $this->shop();
        $good = $this->coupon($business);
        $this->coupon($business, ['code' => 'NEXTOLD', 'expires_at' => now()->subDay()]);
        $this->coupon($business, ['code' => 'NEXTUSED', 'used_count' => 1]);
        $this->coupon($business, ['code' => 'NEXTBIG', 'min_bill' => 800]);
        $this->coupon($business, ['code' => 'LONGAGO', 'expires_at' => now()->subDays(60)]);
        $this->coupon($business, ['code' => 'SOMEONE', 'phone' => '9876500099']);
        $this->coupon($otherShop, ['code' => 'ELSEWHERE']);
        // Shop codes: one was sent to this customer on WhatsApp, one was not.
        $this->coupon($business, ['code' => 'DIWALI15', 'kind' => 'code', 'phone' => null, 'usage_limit' => null, 'value' => 40]);
        $this->coupon($business, ['code' => 'DIWALI', 'kind' => 'code', 'phone' => null, 'usage_limit' => null]);
        WhatsAppMessage::create(['business_id' => $business->id, 'purpose' => 'campaign', 'phone' => self::PHONE, 'status' => 'read', 'body' => 'Use code *DIWALI15* on your next order.']);

        $list = collect($this->look($owner, $this->bill($owner, $product))['coupons'])->keyBy('code');
        $this->assertEqualsCanonicalizing([$good->code, 'NEXTOLD', 'NEXTUSED', 'NEXTBIG', 'DIWALI15'], $list->keys()->all());
        $this->assertTrue($list[$good->code]['usable']);
        $this->assertEquals(100, $list[$good->code]['saves']);
        $this->assertNotNull($list[$good->code]['expiresAt']);
        $this->assertTrue($list['DIWALI15']['usable']);
        $this->assertSame('Expired.', $list['NEXTOLD']['reason']);
        $this->assertSame('Already used.', $list['NEXTUSED']['reason']);
        $this->assertSame('Add ₹300 more to use it.', $list['NEXTBIG']['reason']);
    }

    public function test_a_coupon_goes_on_the_bill_replaces_the_shop_discount_and_comes_off(): void
    {
        [$owner, $business, $product] = $this->shop();
        $coupon = $this->coupon($business);
        $id = $this->bill($owner, $product, ['discount' => ['type' => 'percent', 'value' => 10]]);

        $this->edit($owner, $id, ['customerPhone' => self::PHONE, 'couponCode' => $coupon->code])->assertOk()
            ->assertJsonPath('data.couponCode', $coupon->code)->assertJsonPath('data.couponDiscount', 100)
            ->assertJsonPath('data.manualDiscount', 0)->assertJsonPath('data.total', 400);
        $this->assertSame(1, $coupon->fresh()->used_count);
        // Sending it again counts it once; the list still says it is fine on this bill.
        $this->edit($owner, $id, ['couponCode' => $coupon->code])->assertOk()->assertJsonPath('data.total', 400);
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertTrue($this->look($owner, $id)['coupons'][0]['usable']);

        // One discount at a time.
        $this->edit($owner, $id, ['discount' => ['type' => 'amount', 'value' => 50]])->assertStatus(422);
        $this->edit($owner, $id, ['couponCode' => '', 'discount' => ['type' => 'amount', 'value' => 50]])->assertOk()
            ->assertJsonPath('data.couponCode', null)->assertJsonPath('data.total', 450);
        $this->assertSame(0, $coupon->fresh()->used_count);
    }

    public function test_a_coupon_of_someone_else_expired_or_used_is_refused(): void
    {
        [$owner, $business, $product] = $this->shop();
        $someone = $this->coupon($business, ['phone' => '9876500099']);
        $old = $this->coupon($business, ['expires_at' => now()->subDay()]);
        $once = $this->coupon($business);
        $id = $this->bill($owner, $product, ['customerPhone' => self::PHONE]);
        $this->edit($owner, $id, ['couponCode' => $someone->code])->assertStatus(422);
        $this->edit($owner, $id, ['couponCode' => $old->code])->assertStatus(422);
        $this->edit($owner, $id, ['couponCode' => $once->code])->assertOk();

        $second = $this->bill($owner, $product, ['customerPhone' => self::PHONE]);
        $this->edit($owner, $second, ['couponCode' => $once->code])->assertStatus(422);
        // The first bill is cancelled: the coupon works again.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'cancelled', 'reason' => 'Left'])->assertOk();
        $this->edit($owner, $second, ['couponCode' => $once->code])->assertOk()->assertJsonPath('data.total', 400);
    }

    public function test_a_listee_customers_coupon_links_the_bill_and_leaves_with_them(): void
    {
        [$owner, $business, $product] = $this->shop();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $coupon = $this->coupon($business, ['customer_id' => $user->id, 'phone' => null]);
        $id = $this->bill($owner, $product);

        $this->edit($owner, $id, ['customerPhone' => self::PHONE, 'couponCode' => $coupon->code])->assertOk()->assertJsonPath('data.total', 400);
        $this->assertSame($user->id, Order::where('uuid', $id)->value('customer_id'));
        $this->assertDatabaseHas('coupon_redemptions', ['coupon_id' => $coupon->id, 'customer_id' => $user->id, 'amount' => 100]);

        // Another mobile on the bill: it was not their coupon.
        $this->edit($owner, $id, ['customerPhone' => '9876500099'])->assertOk()->assertJsonPath('data.couponCode', null)->assertJsonPath('data.total', 500);
        $this->assertSame(0, $coupon->fresh()->used_count);
        $this->assertDatabaseCount('coupon_redemptions', 0);
    }

    public function test_the_shops_bill_offer_steps_aside_for_a_better_coupon_and_returns(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->as($owner)->putJson('/api/v1/business/rewards', ['bill_discount' => ['type' => 'flat', 'value' => 60, 'min_bill' => 400], 'comeback' => null, 'loyalty' => null])->assertOk();
        $better = $this->coupon($business);
        $small = $this->coupon($business, ['value' => 30]);
        $id = $this->bill($owner, $product, ['customerPhone' => self::PHONE]);

        $this->edit($owner, $id, ['couponCode' => $small->code])->assertStatus(422);
        $this->edit($owner, $id, ['couponCode' => $better->code])->assertOk()->assertJsonPath('data.billDiscount', 0)->assertJsonPath('data.total', 400);
        $this->assertEquals(60, $this->look($owner, $id)['billOffer']);
        $this->edit($owner, $id, ['couponCode' => ''])->assertOk()->assertJsonPath('data.billDiscount', 60)->assertJsonPath('data.total', 440);
    }

    public function test_a_code_given_to_one_mobile_is_not_shown_to_other_customers(): void
    {
        [$owner, $business, $product] = $this->shop();
        $coupon = $this->coupon($business);
        $quote = fn (?string $phone) => $this->as($owner)->postJson('/api/v1/business/orders/quote', array_filter([
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]], 'customerPhone' => $phone,
        ]))->assertOk()->json('data.coupons.*.code');

        $this->assertSame([], $quote(null));
        $this->assertSame([], $quote('9876500099'));
        $this->assertSame([$coupon->code], $quote(self::PHONE));
    }
}
