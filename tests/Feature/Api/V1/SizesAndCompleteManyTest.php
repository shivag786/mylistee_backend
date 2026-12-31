<?php

namespace Tests\Feature\Api\V1;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\ComboItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Half and Full are chosen apart in combos and game prizes, and many orders
 * can be marked paid and done in one tap.
 */
class SizesAndCompleteManyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    private Product $momos;

    private Product $cola;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->businessOwner()->create();
        $this->shop = Business::factory()->create(['owner_id' => $this->owner->id, 'status' => 'active']);
        $this->momos = Product::factory()->create(['business_id' => $this->shop->id, 'name' => 'Momos', 'selling_price' => 60, 'mrp' => null, 'options' => [
            'variants' => [['id' => 'h1', 'name' => 'Half', 'price' => 60], ['id' => 'f1', 'name' => 'Full', 'price' => 110]],
        ]]);
        config()->set('games.shops', [$this->shop->slug]);
        $this->cola = Product::factory()->create(['business_id' => $this->shop->id, 'name' => 'Cola', 'selling_price' => 40, 'mrp' => null, 'options' => null]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function combo(array $items, array $extra = [])
    {
        return $this->as($this->owner)->postJson('/api/v1/business/combos', ['combo_price' => 130, 'items' => $items, ...$extra]);
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
    }

    private function order(array $item, bool $accept = true): string
    {
        $id = $this->as($this->customer())->postJson('/api/v1/orders', ['business' => $this->shop->slug, 'items' => [$item]])
            ->assertCreated()->json('data.id');
        if ($accept) {
            $this->as($this->owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'confirmed'])->assertOk();
        }

        return $id;
    }

    public function test_a_combo_keeps_the_size_and_its_price(): void
    {
        $this->combo([
            ['product_id' => $this->momos->uuid, 'variant' => 'f1'],
            ['product_id' => $this->cola->uuid],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Momos (Full) + Cola')
            ->assertJsonPath('data.totalPrice', 150)
            ->assertJsonPath('data.savings', 20)
            ->assertJsonPath('data.items.0.variant', 'f1')
            ->assertJsonPath('data.items.0.size', 'Full')
            ->assertJsonPath('data.items.0.sellingPrice', 110)
            ->assertJsonPath('data.items.1.size', null);
    }

    public function test_half_and_full_of_one_dish_fit_in_a_combo_but_not_the_same_one_twice(): void
    {
        $half = ['product_id' => $this->momos->uuid, 'variant' => 'h1'];
        $full = ['product_id' => $this->momos->uuid, 'variant' => 'f1'];
        $this->combo([$half, $full])->assertCreated()->assertJsonPath('data.totalPrice', 170);
        $this->combo([$half, $half])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->combo([['product_id' => $this->momos->uuid, 'variant' => 'zz'], $full])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->combo([['product_id' => $this->cola->uuid], ['product_id' => $this->cola->uuid]])->assertStatus(422);
    }

    public function test_a_combo_from_an_older_app_has_no_size_and_still_works(): void
    {
        $this->combo([['product_id' => $this->momos->uuid], ['product_id' => $this->cola->uuid]], ['combo_price' => 80])
            ->assertCreated()->assertJsonPath('data.name', 'Momos + Cola')->assertJsonPath('data.totalPrice', 100);
        $this->assertNull(ComboItem::query()->first()->variant_id);
    }

    public function test_the_kitchen_sees_the_size_when_the_combo_has_a_name_of_its_own(): void
    {
        $items = [['product_id' => $this->momos->uuid, 'variant' => 'h1', 'quantity' => 2], ['product_id' => $this->cola->uuid]];
        $named = $this->combo($items, ['name' => 'Evening combo'])->json('data.id');
        $plain = $this->combo($items)->json('data.id');

        $line = Order::where('uuid', $this->order(['type' => 'combo', 'id' => $named]))->first()->items->first();
        $this->assertSame(['2× Momos (Half)', 'Cola'], $line->options['addons']);
        $line = Order::where('uuid', $this->order(['type' => 'combo', 'id' => $plain]))->first()->items->first();
        $this->assertNull($line->options, 'the name already says it');
    }

    public function test_a_game_lists_each_size_only_for_a_page_that_asks(): void
    {
        $old = $this->as($this->owner)->getJson('/api/v1/business/games/burger')->assertOk()->json('data.menu');
        $this->assertCount(2, $old);

        $menu = collect($this->as($this->owner)->getJson('/api/v1/business/games/burger?sizes=1')->assertOk()->json('data.menu'));
        $this->assertCount(3, $menu);
        $this->assertEquals(['Half' => 60, 'Full' => 110], $menu->whereNotNull('size')->pluck('price', 'size')->sort()->all());

        $page = $this->as($this->owner)->postJson('/api/v1/business/games/burger/start?sizes=1', [
            'always' => true, 'show' => 1,
            'prizes' => [['kind' => 'product', 'price' => 90, 'items' => [['productId' => $this->momos->uuid, 'variant' => 'f1']]]],
        ])->assertOk()->json('data');
        $prize = $page['run']['prizes'][0] ?? $page['last']['prizes'][0];
        $this->assertSame('Momos (Full)', $prize['name']);
        $this->assertEquals(110, $prize['normalPrice']);
        $this->assertSame('f1', $prize['items'][0]['variant']);
    }

    public function test_many_orders_are_paid_and_done_in_one_tap(): void
    {
        $item = ['type' => 'product', 'id' => $this->cola->uuid, 'quantity' => 1];
        [$cash, $upi, $new] = [$this->order($item), $this->order($item), $this->order($item, accept: false)];

        $res = $this->as($this->owner)->postJson('/api/v1/business/orders/complete', ['orders' => [
            ['id' => $cash, 'payment_method' => 'cod'],
            ['id' => $upi, 'payment_method' => 'upi'],
            ['id' => $new, 'payment_method' => 'cod'],
        ]])->assertOk()->assertJsonPath('data.done', [$cash, $upi])->assertJsonPath('data.skipped.0.reason', 'Accept it first.');
        $this->assertEquals(80, $res->json('data.amount'));

        $this->assertSame(['cod', 'upi'], [Order::firstWhere('uuid', $cash)->payment_method->value, Order::firstWhere('uuid', $upi)->payment_method->value]);
        $this->assertSame(OrderStatus::Placed, Order::firstWhere('uuid', $new)->status);

        // A second tap takes no money again.
        $this->as($this->owner)->postJson('/api/v1/business/orders/complete', ['orders' => [['id' => $cash, 'payment_method' => 'upi']]])
            ->assertOk()->assertJsonPath('data.done', [])->assertJsonPath('data.skipped.0.reason', 'It is already done.');
        $this->assertSame('cod', Order::firstWhere('uuid', $cash)->payment_method->value);
    }

    public function test_only_this_shops_orders_and_no_khata_together(): void
    {
        $id = $this->order(['type' => 'product', 'id' => $this->cola->uuid]);
        $other = User::factory()->businessOwner()->create();
        Business::factory()->create(['owner_id' => $other->id, 'status' => 'active']);

        $this->as($other)->postJson('/api/v1/business/orders/complete', ['orders' => [['id' => $id, 'payment_method' => 'cod']]])
            ->assertOk()->assertJsonPath('data.done', []);
        $this->as($this->owner)->postJson('/api/v1/business/orders/complete', ['orders' => [['id' => $id, 'payment_method' => 'credit']]])
            ->assertStatus(422);
        $this->assertSame(OrderStatus::Confirmed, Order::firstWhere('uuid', $id)->status);
    }
}
