<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\Combo;
use App\Models\ComboItem;
use App\Models\Order;
use App\Models\OwnerAlert;
use App\Models\Product;
use App\Models\RawMaterial;
use App\Models\RawMaterialMovement;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Raw stock: recipes take raw materials off the stock as dishes sell (per
 * size, inside combos too), edits and cancellations give back exactly what
 * was taken, purchases move the average cost, mistakes can be undone, and
 * the report shows use and food cost.
 */
class RawStockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** @return array{0: User, 1: Business, 2: Product} a shop with Paneer Tikka in Half / Full */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $tikka = Product::factory()->create([
            'business_id' => $business->id,
            'name' => 'Paneer Tikka',
            'selling_price' => 200,
            'stock_qty' => null,
            'options' => ['variants' => [
                ['id' => 'h', 'name' => 'Half', 'price' => 120],
                ['id' => 'f', 'name' => 'Full', 'price' => 200],
            ]],
        ]);

        return [$owner, $business, $tikka];
    }

    private function material(User $owner, array $data): string
    {
        return $this->as($owner)->postJson('/api/v1/business/raw-materials', $data)->assertCreated()->json('data.id');
    }

    private function stock(string $name): float
    {
        return RawMaterial::where('name', $name)->value('stock_qty');
    }

    private function order(User $owner, array $items): TestResponse
    {
        return $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $items]);
    }

    /** Paneer (kg) and oil (l) with a recipe: 150 g + 20 ml a plate, the Full size 250 g + 30 ml. */
    private function withRecipe(User $owner, Product $tikka): array
    {
        $paneer = $this->material($owner, ['name' => 'Paneer', 'unit' => 'kg', 'openingStock' => 5, 'lowStockAt' => 4]);
        $oil = $this->material($owner, ['name' => 'Oil', 'unit' => 'l', 'openingStock' => 2000, 'openingUnit' => 'ml']);

        $this->as($owner)->putJson("/api/v1/business/raw-materials/recipes/{$tikka->uuid}", ['lines' => [
            ['materialId' => $paneer, 'quantity' => 150, 'unit' => 'g'],
            ['materialId' => $oil, 'quantity' => 20, 'unit' => 'ml'],
        ]])->assertOk()
            ->assertJsonPath('data.recipe.lines.0.name', 'Oil')
            ->assertJsonPath('data.recipe.lines.1.quantity', 0.15);
        $this->as($owner)->putJson("/api/v1/business/raw-materials/recipes/{$tikka->uuid}", ['variantId' => 'f', 'lines' => [
            ['materialId' => $paneer, 'quantity' => 0.25],
            ['materialId' => $oil, 'quantity' => 30, 'unit' => 'ml'],
        ]])->assertOk()->assertJsonCount(2, 'data.sizes.1.lines');

        return [$paneer, $oil];
    }

    public function test_a_sale_takes_its_recipe_off_raw_stock_per_size(): void
    {
        [$owner, , $tikka] = $this->shop();
        $this->withRecipe($owner, $tikka);
        $this->assertSame(5.0, $this->stock('Paneer'));
        $this->assertSame(2.0, $this->stock('Oil'));

        // Half has no recipe of its own: it uses the dish's (150 g); Full uses its own (250 g).
        $this->order($owner, [
            ['type' => 'product', 'id' => $tikka->uuid, 'variant' => 'h', 'quantity' => 2],
            ['type' => 'product', 'id' => $tikka->uuid, 'variant' => 'f', 'quantity' => 1],
        ])->assertCreated();

        $this->assertSame(4.45, $this->stock('Paneer'));
        $this->assertSame(1.93, $this->stock('Oil'));
        $order = Order::first();
        $paneerId = RawMaterial::where('name', 'Paneer')->value('id');
        $this->assertEqualsWithDelta(0.55, $order->raw_deducted[$paneerId], 0.0001);
        $this->assertDatabaseHas('raw_material_movements', ['raw_material_id' => $paneerId, 'type' => 'sale', 'order_id' => $order->id]);
    }

    public function test_edits_and_cancellation_give_back_exactly_what_was_taken(): void
    {
        [$owner, , $tikka] = $this->shop();
        $this->withRecipe($owner, $tikka);
        $id = $this->order($owner, [['type' => 'product', 'id' => $tikka->uuid, 'variant' => 'f', 'quantity' => 3]])->assertCreated()->json('data.id');
        $this->assertSame(4.25, $this->stock('Paneer'));

        // A recipe change later doesn't change what this order gives back.
        $paneer = RawMaterial::where('name', 'Paneer')->value('uuid');
        $this->as($owner)->putJson("/api/v1/business/raw-materials/recipes/{$tikka->uuid}", ['variantId' => 'f', 'lines' => [
            ['materialId' => $paneer, 'quantity' => 1],
        ]])->assertOk();

        $itemId = Order::first()->items()->value('id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['quantities' => [$itemId => 1]])->assertOk();
        $this->assertSame(4.75, $this->stock('Paneer'));

        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['add' => [['type' => 'product', 'id' => $tikka->uuid, 'variant' => 'h', 'quantity' => 1]]])->assertOk();
        $this->assertSame(4.6, $this->stock('Paneer'));

        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(5.0, $this->stock('Paneer'));
        $this->assertSame(2.0, $this->stock('Oil'));
        $this->assertNull(Order::first()->raw_deducted);
    }

    public function test_a_combo_uses_each_dishs_recipe(): void
    {
        [$owner, $business, $tikka] = $this->shop();
        $this->withRecipe($owner, $tikka);
        $combo = Combo::factory()->create(['business_id' => $business->id, 'combo_price' => 350]);
        ComboItem::create(['combo_id' => $combo->id, 'product_id' => $tikka->id, 'quantity' => 2]);

        $this->order($owner, [['type' => 'combo', 'id' => $combo->uuid, 'quantity' => 1]])->assertCreated();

        $this->assertSame(4.7, $this->stock('Paneer'));
    }

    public function test_shops_without_raw_stock_are_untouched(): void
    {
        [$owner, , $tikka] = $this->shop();
        $this->order($owner, [['type' => 'product', 'id' => $tikka->uuid, 'variant' => 'h']])->assertCreated();

        $this->assertNull(Order::first()->raw_deducted);
        $this->assertNull(Order::first()->items()->first()->raw_per_unit);
        $this->assertSame(0, RawMaterialMovement::count());
    }

    public function test_purchases_move_the_average_cost_and_can_be_undone(): void
    {
        [$owner, , $tikka] = $this->shop();
        $paneer = $this->material($owner, ['name' => 'Paneer', 'unit' => 'kg']);

        $this->as($owner)->postJson('/api/v1/business/raw-materials/purchases', ['supplier' => 'Dairy', 'items' => [
            ['materialId' => $paneer, 'quantity' => 2, 'amount' => 600],
        ]])->assertCreated()->assertJsonPath('data.total', 600);
        $this->assertSame(300.0, RawMaterial::first()->cost_per_unit);

        $last = $this->as($owner)->postJson("/api/v1/business/raw-materials/{$paneer}/movements", [
            'type' => 'purchase', 'quantity' => 2000, 'unit' => 'g', 'amount' => 800,
        ])->assertCreated()
            ->assertJsonPath('data.material.stock', 4)
            ->assertJsonPath('data.material.costPerUnit', 350)
            ->assertJsonPath('data.movement.canUndo', true)
            ->json('data.movement.id');

        // Only the newest entry can be undone; undoing puts stock and cost back.
        $first = RawMaterialMovement::orderBy('id')->value('uuid');
        $this->as($owner)->deleteJson("/api/v1/business/raw-materials/movements/{$first}")->assertStatus(422);
        $this->as($owner)->deleteJson("/api/v1/business/raw-materials/movements/{$last}")->assertOk()
            ->assertJsonPath('data.material.stock', 2)
            ->assertJsonPath('data.material.costPerUnit', 300);
    }

    public function test_wastage_and_a_count_change_stock_and_alert_when_low(): void
    {
        [$owner] = $this->shop();
        $paneer = $this->material($owner, ['name' => 'Paneer', 'unit' => 'kg', 'openingStock' => 5, 'lowStockAt' => 1]);

        $this->as($owner)->postJson("/api/v1/business/raw-materials/{$paneer}/movements", ['type' => 'wastage', 'quantity' => 500, 'unit' => 'g', 'note' => 'Spoilt'])
            ->assertCreated()->assertJsonPath('data.material.stock', 4.5);
        $this->assertSame(0, OwnerAlert::count());

        $this->as($owner)->postJson("/api/v1/business/raw-materials/{$paneer}/movements", ['type' => 'count', 'quantity' => 4.5])
            ->assertCreated()->assertJsonPath('data.movement', null);
        $this->as($owner)->postJson("/api/v1/business/raw-materials/{$paneer}/movements", ['type' => 'count', 'quantity' => 4])
            ->assertCreated()->assertJsonPath('data.movement.quantity', -0.5);

        $this->as($owner)->postJson("/api/v1/business/raw-materials/{$paneer}/movements", ['type' => 'wastage', 'quantity' => 3.2])->assertCreated();
        $this->assertSame(1, OwnerAlert::where('type', 'low_stock')->count());
        $this->as($owner)->getJson('/api/v1/business/raw-materials')->assertOk()
            ->assertJsonPath('data.summary.low', 1)
            ->assertJsonPath('data.materials.0.isLow', true);
    }

    public function test_units_must_match_the_kind_of_item(): void
    {
        [$owner, , $tikka] = $this->shop();
        $eggs = $this->material($owner, ['name' => 'Eggs', 'unit' => 'pcs', 'openingStock' => 30]);

        $this->as($owner)->postJson("/api/v1/business/raw-materials/{$eggs}/movements", ['type' => 'purchase', 'quantity' => 2, 'unit' => 'kg'])
            ->assertStatus(422)->assertJsonValidationErrors('unit');
        $this->as($owner)->putJson("/api/v1/business/raw-materials/recipes/{$tikka->uuid}", ['lines' => [['materialId' => $eggs, 'quantity' => 1, 'unit' => 'g']]])
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.unit');
        $this->as($owner)->putJson("/api/v1/business/raw-materials/recipes/{$tikka->uuid}", ['variantId' => 'x', 'lines' => []])
            ->assertStatus(422)->assertJsonValidationErrors('variantId');
        // Unit can't change once the item has stock entries.
        $this->as($owner)->putJson("/api/v1/business/raw-materials/{$eggs}", ['unit' => 'pack'])->assertStatus(422);
        $this->as($owner)->postJson('/api/v1/business/raw-materials', ['name' => 'eggs', 'unit' => 'pcs'])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_the_report_shows_use_and_food_cost(): void
    {
        [$owner, , $tikka] = $this->shop();
        [$paneer] = $this->withRecipe($owner, $tikka);
        $this->as($owner)->putJson("/api/v1/business/raw-materials/{$paneer}", ['costPerUnit' => 400])->assertOk();

        $this->order($owner, [['type' => 'product', 'id' => $tikka->uuid, 'variant' => 'f', 'quantity' => 2]])->assertCreated();
        $id = Order::first()->uuid;
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'paid', 'paymentMethod' => 'cod'])->assertOk();

        $report = $this->as($owner)->getJson('/api/v1/business/raw-materials/report?period=today')->assertOk();
        $paneerRow = collect($report->json('data.rows'))->firstWhere('name', 'Paneer');
        $this->assertEqualsWithDelta(0.5, $paneerRow['used'], 0.0001);
        $this->assertEqualsWithDelta(200, $paneerRow['usedCost'], 0.01);
        $report->assertJsonPath('data.totals.sales', 400)
            ->assertJsonPath('data.totals.foodCostPercent', 50);

        $this->as($owner)->getJson('/api/v1/business/raw-materials/recipes')->assertOk()
            ->assertJsonPath('data.0.name', 'Paneer Tikka')
            ->assertJsonPath('data.0.items', 2)
            ->assertJsonPath('data.0.sizesWithRecipe', 1);
    }

    public function test_staff_need_the_raw_stock_permission(): void
    {
        [$owner] = $this->shop();
        $paneer = $this->material($owner, ['name' => 'Paneer', 'unit' => 'kg']);

        $phone = '98'.random_int(10000000, 99999999);
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Ravi', 'phone' => $phone, 'pin' => '4826', 'role' => 'cashier'])->assertCreated();
        $staff = BusinessStaff::where('phone', $phone)->firstOrFail()->user;

        $this->as($staff)->getJson('/api/v1/business/raw-materials')->assertForbidden();
        $this->as($staff)->postJson("/api/v1/business/raw-materials/{$paneer}/movements", ['type' => 'wastage', 'quantity' => 1])->assertForbidden();
    }
}
