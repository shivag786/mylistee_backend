<?php

namespace Tests\Feature\Api\V1;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OwnerAlert;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Paying the shop's own UPI: the customer never marks a bill paid, the shop
 * does after looking at its bank. And a second order that soon joins the first
 * bill, at the same shop only.
 */
class UpiPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    private Product $momos;

    private Product $cola;

    private User $neha;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->owner, $this->shop, $this->momos, $this->cola] = $this->newShop();
        $this->neha = $this->customer();
        $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => 'sunrise@okaxis', 'upiName' => 'Sunrise Cafe', 'pin' => '4826'])->assertOk();
    }

    /** @return array{0: User, 1: Business, 2: Product, 3: Product} */
    private function newShop(): array
    {
        $owner = User::factory()->businessOwner()->create(['pin' => '4826']);
        $shop = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active']);

        return [
            $owner,
            $shop,
            Product::factory()->create(['business_id' => $shop->id, 'name' => 'Momos', 'selling_price' => 110, 'mrp' => null, 'options' => null]),
            Product::factory()->create(['business_id' => $shop->id, 'name' => 'Cola', 'selling_price' => 40, 'mrp' => null, 'options' => null]),
        ];
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function item(Product $p, int $n = 1): array
    {
        return ['type' => 'product', 'id' => $p->uuid, 'quantity' => $n];
    }

    private function place(string $pay = 'upi', bool $accept = true, array $extra = []): string
    {
        $id = $this->as($this->neha)->postJson('/api/v1/orders', [
            'business' => $this->shop->slug, 'items' => [$this->item($this->momos)], 'paymentChoice' => $pay, ...$extra,
        ])->assertCreated()->json('data.id');
        if ($accept) {
            $this->mark($id, ['status' => 'confirmed'])->assertOk();
        }

        return $id;
    }

    private function mark(string $id, array $data)
    {
        return $this->as($this->owner)->patchJson("/api/v1/business/orders/{$id}/status", $data);
    }

    private function answer(array $ids, bool $received)
    {
        return $this->as($this->owner)->postJson('/api/v1/business/orders/upi-checks', ['orders' => $ids, 'received' => $received]);
    }

    private function joins(array $extra = [], ?Business $shop = null, ?Product $product = null): ?array
    {
        return $this->as($this->neha)->postJson('/api/v1/orders/quote', [
            'business' => ($shop ?? $this->shop)->slug, 'items' => [$this->item($product ?? $this->cola)], ...$extra,
        ])->assertOk()->json('data.joins');
    }

    public function test_a_new_upi_id_needs_the_login_pin_and_the_owner_is_told(): void
    {
        $this->assertSame(1, OwnerAlert::where('type', 'upi_changed')->count());

        foreach ([[], ['pin' => '1111']] as $pin) {
            $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => 'thief@ybl', ...$pin])
                ->assertStatus(422)->assertJsonValidationErrors('pin');
            $this->as($this->owner)->putJson('/api/v1/business/billing', ['upiId' => 'thief@ybl', ...$pin])
                ->assertStatus(422)->assertJsonValidationErrors('pin');
        }
        $this->assertSame('sunrise@okaxis', $this->shop->fresh()->posSettings()->upi_id);

        // The name alone needs no PIN.
        $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => 'sunrise@okaxis', 'upiName' => 'Sunrise'])
            ->assertOk()->assertJsonPath('data.upi.name', 'Sunrise')->assertJsonPath('data.upi.on', true);
        $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => 'new@okaxis', 'pin' => '4826'])->assertOk();
        $this->assertSame(2, OwnerAlert::where('type', 'upi_changed')->count());

        // No ID, no UPI.
        $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => null, 'pin' => '4826'])
            ->assertOk()->assertJsonPath('data.upi.on', false);
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['upi' => true])->assertStatus(422);
    }

    public function test_guessing_the_pin_is_locked_out(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => 'thief@ybl', 'pin' => '1111']);
        }
        $this->travel(61)->seconds(); // past the route's own limit, not past the lockout
        $this->as($this->owner)->putJson('/api/v1/business/upi', ['upiId' => 'thief@ybl', 'pin' => '4826'])->assertStatus(422);
        $this->assertSame('sunrise@okaxis', $this->shop->fresh()->posSettings()->upi_id);
    }

    public function test_the_menu_says_when_upi_can_be_paid(): void
    {
        $this->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.business.service.payment.upiAvailable', true);
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['upi' => false])->assertOk()->assertJsonPath('data.upi.on', false);
        $this->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.business.service.payment.upiAvailable', false);
        $this->as($this->neha)->postJson('/api/v1/orders', ['business' => $this->shop->slug, 'items' => [$this->item($this->momos)], 'paymentChoice' => 'upi'])
            ->assertStatus(422)->assertJsonValidationErrors('paymentChoice');
    }

    public function test_only_the_shop_marks_it_received(): void
    {
        $id = $this->place();
        $this->as($this->neha)->getJson("/api/v1/orders/{$id}")
            ->assertJsonPath('data.upiState', 'waiting')->assertJsonPath('data.amountDue', 110)->assertJsonPath('data.status', 'confirmed');
        // The customer cannot answer for the shop.
        $this->as($this->neha)->postJson('/api/v1/business/orders/upi-checks', ['orders' => [$id], 'received' => true])->assertForbidden();

        $this->as($this->owner)->getJson('/api/v1/business/orders/upi-checks')->assertOk()
            ->assertJsonPath('data.waiting.0.id', $id)->assertJsonPath('data.waiting.0.upiAmount', 110)->assertJsonCount(0, 'data.old');
        $this->answer([$id], true)->assertOk()->assertJsonCount(0, 'data.waiting')->assertJsonPath('data.today', 1);

        $this->getJson("/api/v1/pay/{$id}")->assertJsonPath('data.state', 'paid')->assertJsonPath('data.upiState', 'received');
        // Still being made; then one tap completes it as paid by UPI.
        $this->assertSame(OrderStatus::Confirmed, Order::where('uuid', $id)->first()->status);
        $this->mark($id, ['status' => 'paid'])->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.paymentMethod', 'upi')->assertJsonPath('data.paymentSplit', null);
    }

    public function test_not_received_tells_the_customer_and_can_be_put_right(): void
    {
        $id = $this->place();
        $this->answer([$id], false)->assertOk()->assertJsonPath('data.week.missing', 1)->assertJsonPath('data.week.missingAmount', 110);
        $this->assertTrue(Notification::where('user_id', $this->neha->id)->where('title', 'Payment not found')->exists());
        $this->getJson("/api/v1/pay/{$id}")->assertJsonPath('data.state', 'due')->assertJsonPath('data.upiState', 'missing')->assertJsonPath('data.amountDue', 110);

        $this->answer([$id], true)->assertOk()->assertJsonPath('data.week.missing', 0);
        $this->assertSame(0.0, Order::where('uuid', $id)->first()->amountDue());
        // A wrong tap on Received comes back too, and never counts twice.
        $this->answer([$id], true)->assertOk();
        $this->answer([$id], false)->assertOk();
        $this->assertSame(110.0, Order::where('uuid', $id)->first()->amountDue());
        // Paid in cash after all: nothing is missing any more.
        $this->mark($id, ['status' => 'paid', 'payment_method' => 'cod'])->assertOk()->assertJsonPath('data.paymentMethod', 'cod');
        $this->as($this->owner)->getJson('/api/v1/business/orders/upi-checks')->assertJsonPath('data.week.missing', 0);
    }

    public function test_pay_later_then_now_asks_the_shop_once(): void
    {
        $id = $this->place('cod');
        $this->as($this->neha)->getJson('/api/v1/orders')->assertJsonPath('data.0.canPayUpi', true)->assertJsonPath('data.0.upiState', null);
        $title = 'Check your bank: ₹110 by UPI';
        foreach ([1, 2] as $_) {
            $this->postJson("/api/v1/pay/{$id}", ['when' => 'now'])->assertOk()->assertJsonPath('data.upiState', 'waiting')->assertJsonPath('data.state', 'due');
        }
        $this->assertSame(1, Notification::where('user_id', $this->owner->id)->where('title', $title)->count());
        $this->postJson("/api/v1/pay/{$id}", ['when' => 'later'])->assertOk()->assertJsonPath('data.upiState', null);
        $this->as($this->owner)->getJson('/api/v1/business/orders/upi-checks')->assertJsonCount(0, 'data.waiting');
    }

    public function test_more_food_after_the_upi_money_is_split_on_the_bill(): void
    {
        $id = $this->place();
        $this->answer([$id], true)->assertOk();
        $this->as($this->owner)->patchJson("/api/v1/business/orders/{$id}", ['add' => [$this->item($this->cola)]])->assertOk()->assertJsonPath('data.amountDue', 40);
        $this->mark($id, ['status' => 'paid', 'payment_method' => 'cod'])->assertOk()
            ->assertJsonPath('data.paymentMethod', 'upi')
            ->assertJsonPath('data.paymentSplit.0.amount', 110)
            ->assertJsonPath('data.paymentSplit.1.method', 'cod')
            ->assertJsonPath('data.paymentSplit.1.amount', 40);
    }

    public function test_old_payments_are_cleared_together_and_close_their_orders(): void
    {
        $a = $this->place();
        $b = $this->place();
        $this->answer([$this->place()], true)->assertJsonPath('data.suggestListeePay', false);
        $this->travel(1)->days();
        $c = $this->place();

        $this->as($this->owner)->getJson('/api/v1/business/orders/upi-checks')
            ->assertJsonCount(2, 'data.old')->assertJsonCount(1, 'data.waiting')->assertJsonPath('data.waiting.0.id', $c);
        $this->answer([$a, $b], true)->assertOk()->assertJsonCount(0, 'data.old')->assertJsonPath('data.today', 2);
        $this->answer([$c], true)->assertJsonPath('data.suggestListeePay', true);
        $this->assertSame([OrderStatus::Completed, OrderStatus::Completed, OrderStatus::Confirmed], collect([$a, $b, $c])->map(fn ($id) => Order::where('uuid', $id)->first()->status)->all());
        // Another shop's order is not theirs to answer.
        [$other] = $this->newShop();
        $this->as($other)->postJson('/api/v1/business/orders/upi-checks', ['orders' => [$c], 'received' => true])->assertNotFound();
    }

    public function test_auto_paid_asks_nothing_and_closes_as_upi(): void
    {
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['autoPaid' => true])->assertOk()->assertJsonPath('data.upi.autoPaid', true);
        $id = $this->place();
        $this->as($this->owner)->getJson('/api/v1/business/orders/upi-checks')->assertJsonCount(0, 'data.waiting')->assertJsonPath('data.autoPaid', true);
        // The customer still has to pay: never shown as paid before the order is complete.
        $this->getJson("/api/v1/pay/{$id}")->assertJsonPath('data.state', 'due')->assertJsonPath('data.upiState', 'waiting');
        $this->mark($id, ['status' => 'paid'])->assertOk()->assertJsonPath('data.paymentMethod', 'upi')->assertJsonPath('data.status', 'completed');
    }

    public function test_staff_need_leave_to_answer(): void
    {
        $id = $this->place();
        $staff = $this->shop->staff()->create(['user_id' => User::factory()->create(['role' => UserRole::Staff])->id, 'name' => 'Ravi', 'phone' => '9876500011', 'role' => 'waiter', 'permissions' => ['take_orders'], 'active' => true]);
        $this->as($staff->user)->postJson('/api/v1/business/orders/upi-checks', ['orders' => [$id], 'received' => true])->assertForbidden();
        $staff->update(['permissions' => ['settle_bills']]);
        $this->as($staff->user->fresh())->postJson('/api/v1/business/orders/upi-checks', ['orders' => [$id], 'received' => true])->assertOk();
        $this->as($staff->user->fresh())->putJson('/api/v1/business/upi', ['upiId' => 'staff@ybl', 'pin' => '4826'])->assertForbidden();
    }

    public function test_a_second_order_soon_joins_the_first_bill(): void
    {
        $id = $this->place('cod');
        $j = $this->joins();
        $this->assertSame($id, $j['id']);
        $this->assertEquals([110, 40, 150], [$j['total'], $j['adds'], $j['totalAfter']]);
        // Asking changes nothing.
        $this->assertSame(110.0, (float) Order::where('uuid', $id)->first()->total);

        $this->as($this->neha)->postJson("/api/v1/orders/{$id}/items", ['items' => [$this->item($this->cola)]])->assertOk()->assertJsonPath('data.total', 150);
        $this->assertSame(1, Order::count());
    }

    public function test_it_starts_a_new_bill_when_it_should(): void
    {
        $id = $this->place('cod');
        [, $bakery, $cake] = $this->newShop();
        $this->assertNull($this->joins([], $bakery, $cake), 'another shop');
        $this->assertNull($this->joins(['coinsToUse' => 5]), 'coins need their own bill');
        $this->assertNull($this->joins(['serviceType' => 'takeaway']), 'served another way');

        $this->travel(119)->minutes();
        $this->assertNotNull($this->joins());
        $this->travel(2)->minutes();
        $this->assertNull($this->joins(), 'too late');
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['repeatMinutes' => 180])->assertOk()->assertJsonPath('data.repeatMinutes', 180);
        $this->assertNotNull($this->joins());
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['repeatMinutes' => 0])->assertOk();
        $this->assertNull($this->joins(), 'switched off');
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['repeatMinutes' => 45])->assertStatus(422);
        $this->as($this->owner)->putJson('/api/v1/business/pay-ways', ['repeatMinutes' => 240])->assertOk();

        $this->mark($id, ['status' => 'paid'])->assertOk();
        $this->assertNull($this->joins(), 'complete');
    }

    public function test_a_bill_being_paid_or_paid_is_left_alone(): void
    {
        $id = $this->place();
        $this->assertNull($this->joins());
        $this->as($this->neha)->postJson("/api/v1/orders/{$id}/items", ['items' => [$this->item($this->cola)]])->assertStatus(422);
        $this->answer([$id], true)->assertOk();
        $this->assertNull($this->joins());

        // Someone else's bill is never offered.
        $this->neha = $this->customer();
        $this->assertNull($this->joins());
    }
}
