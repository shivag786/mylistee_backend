<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The service (fulfilment) layer over the order flow (Phase 7.6): modes,
 * dining tables, and their effect on placed orders. The base order system is
 * unchanged — a shop with no config still behaves as pickup-only.
 */
class ServiceModeTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);

        return [$owner, $business];
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
    }

    private function token(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    public function test_unconfigured_shop_defaults_orders_to_pickup(): void
    {
        [, $business] = $this->shop();
        $customer = $this->customer();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);

        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.serviceType', 'pickup')
            ->assertJsonPath('data.serviceLabel', 'Pickup')
            ->assertJsonPath('data.deliveryFee', 0);
    }

    public function test_owner_configures_modes_and_tables_and_they_appear_publicly(): void
    {
        [$owner, $business] = $this->shop();

        $this->token($owner)->putJson('/api/v1/business/service-settings', [
            'modes' => ['pickup', 'dine_in', 'delivery'],
            'defaultMode' => 'dine_in',
            'deliveryFee' => 25,
        ])->assertOk()
            ->assertJsonPath('data.defaultMode', 'dine_in')
            ->assertJsonPath('data.deliveryFee', 25);

        $table = $this->token($owner)->postJson('/api/v1/business/tables', [
            'label' => 'Table 5',
            'capacity' => 4,
        ])->assertCreated()
            ->assertJsonPath('data.label', 'Table 5')
            ->json('data');

        $this->assertStringContainsString("?table={$table['id']}", $table['qrUrl']);

        // The public profile advertises the modes + active tables to the customer.
        $this->getJson("/api/v1/businesses/{$business->slug}")
            ->assertOk()
            ->assertJsonPath('data.business.service.defaultMode', 'dine_in')
            ->assertJsonPath('data.business.service.deliveryFee', 25)
            ->assertJsonPath('data.business.tables.0.label', 'Table 5');
    }

    public function test_a_place_is_added_once_and_tables_use_it(): void
    {
        [$owner] = $this->shop();
        $api = '/api/v1/business/tables';

        $roof = $this->token($owner)->postJson("{$api}/areas", ['name' => 'Rooftop', 'kind' => 'rooftop'])->assertCreated()->json('data.id');
        // The same name again gives the same place back.
        $this->token($owner)->postJson("{$api}/areas", ['name' => ' rooftop '])->assertCreated()->assertJsonPath('data.id', $roof);
        $this->token($owner)->postJson("{$api}/areas", ['name' => 'Other'])->assertStatus(422);

        $r1 = $this->token($owner)->postJson($api, ['label' => 'R1', 'capacity' => 4, 'areaId' => $roof])
            ->assertCreated()->assertJsonPath('data.areaId', $roof)->json('data.id');
        $this->token($owner)->postJson($api, ['label' => 'R2', 'areaId' => $roof])->assertCreated();
        // No place picked: it is "Other".
        $this->token($owner)->postJson($api, ['label' => 'T1'])->assertCreated()->assertJsonPath('data.areaId', null);

        // An app that does not send the place leaves it as it is.
        $this->token($owner)->putJson("{$api}/{$r1}", ['label' => 'R1', 'capacity' => 6, 'status' => 'active'])
            ->assertOk()->assertJsonPath('data.areaId', $roof);

        $live = collect($this->token($owner)->getJson("{$api}/live")->assertOk()->json('data.tables'))->pluck('areaId', 'label');
        $this->assertSame(['R1' => $roof, 'R2' => $roof, 'T1' => null], $live->sortKeys()->all());

        // Both stand on the floor plan, apart, and the plan still saves.
        $floor = $this->token($owner)->getJson('/api/v1/business/booking/floor')->assertOk()->json('data');
        $this->assertCount(2, $floor[0]['tables']);
        $this->assertNotSame([$floor[0]['tables'][0]['x'], $floor[0]['tables'][0]['y']], [$floor[0]['tables'][1]['x'], $floor[0]['tables'][1]['y']]);
        $this->token($owner)->putJson('/api/v1/business/booking/floor', ['areas' => [$floor[0]]])->assertOk();

        // A place with tables stays; an empty one can go.
        $this->token($owner)->deleteJson("{$api}/areas/{$roof}")->assertStatus(422);
        foreach (['R1', 'R2'] as $label) {
            $id = collect($this->token($owner)->getJson($api)->json('data'))->firstWhere('label', $label)['id'];
            $this->token($owner)->putJson("{$api}/{$id}", ['label' => $label, 'status' => 'active', 'areaId' => null])
                ->assertOk()->assertJsonPath('data.areaId', null);
        }
        $this->token($owner)->deleteJson("{$api}/areas/{$roof}")->assertOk();
        $this->token($owner)->getJson("{$api}/areas")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_shop_cannot_use_another_shops_place(): void
    {
        [$owner] = $this->shop();
        [$other] = $this->shop();
        $id = $this->token($other)->postJson('/api/v1/business/tables/areas', ['name' => 'Garden'])->json('data.id');

        $this->token($owner)->postJson('/api/v1/business/tables', ['label' => 'T1', 'areaId' => $id])->assertStatus(422);
        $this->token($owner)->deleteJson("/api/v1/business/tables/areas/{$id}")->assertNotFound();
    }

    public function test_dine_in_order_binds_to_a_table(): void
    {
        [$owner, $business] = $this->shop();
        $customer = $this->customer();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);

        $this->token($owner)->putJson('/api/v1/business/service-settings', [
            'modes' => ['pickup', 'dine_in'],
            'defaultMode' => 'pickup',
        ])->assertOk();
        $tableId = $this->token($owner)->postJson('/api/v1/business/tables', ['label' => 'T1'])
            ->json('data.id');

        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'dine_in',
            'table' => $tableId,
        ])->assertCreated()
            ->assertJsonPath('data.serviceType', 'dine_in')
            ->assertJsonPath('data.tableLabel', 'T1-A')
            ->assertJsonPath('data.tableBase', 'T1')
            ->assertJsonPath('data.serviceLabel', 'T1');
    }

    public function test_delivery_adds_the_fee_and_requires_an_address(): void
    {
        [$owner, $business] = $this->shop();
        $customer = $this->customer();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);

        $this->token($owner)->putJson('/api/v1/business/service-settings', [
            'modes' => ['pickup', 'delivery'],
            'defaultMode' => 'pickup',
            'deliveryFee' => 40,
        ])->assertOk();

        // Missing address is rejected.
        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'delivery',
        ])->assertStatus(422);

        // An address without a number to call is rejected too.
        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'delivery',
            'serviceAddress' => '12 MG Road',
        ])->assertStatus(422)->assertJsonValidationErrors('deliveryPhone');

        // With an address, a number and a pin, the fee is folded into the total.
        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'delivery',
            'serviceAddress' => '12 MG Road',
            'deliveryPhone' => '+91 98765 43210',
            'deliveryLat' => 12.9715987,
            'deliveryLng' => 77.5945627,
        ])->assertCreated()
            ->assertJsonPath('data.serviceType', 'delivery')
            ->assertJsonPath('data.subtotal', 100)
            ->assertJsonPath('data.deliveryFee', 40)
            ->assertJsonPath('data.total', 140)
            ->assertJsonPath('data.serviceAddress', '12 MG Road')
            ->assertJsonPath('data.deliveryPhone', '9876543210')
            ->assertJsonPath('data.deliveryLocation.lat', 12.9715987);
    }

    public function test_delivery_falls_back_to_the_account_number_and_free_delivery_costs_nothing(): void
    {
        [$owner, $business] = $this->shop();
        $customer = $this->customer();
        $customer->forceFill(['phone' => '9123456780'])->save();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);

        // Delivery on, no charge entered.
        $this->token($owner)->putJson('/api/v1/business/service-settings', [
            'modes' => ['pickup', 'delivery'],
            'defaultMode' => 'pickup',
            'deliveryFee' => 0,
        ])->assertOk();

        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'delivery',
            'serviceAddress' => '12 MG Road',
        ])->assertCreated()
            ->assertJsonPath('data.deliveryFee', 0)
            ->assertJsonPath('data.total', 100)
            ->assertJsonPath('data.deliveryPhone', '9123456780')
            ->assertJsonPath('data.deliveryLocation', null);
    }

    public function test_the_shop_sees_the_number_to_call_on_every_order(): void
    {
        [$owner, $business] = $this->shop();
        $customer = $this->customer();
        $customer->forceFill(['phone' => '+919123456780'])->save();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);

        // Collected at the shop: no delivery number, so the account's own.
        $placed = $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'pickup',
        ])->assertCreated()->assertJsonMissingPath('data.customerPhone');

        $this->token($owner)->getJson('/api/v1/business/orders')
            ->assertOk()
            ->assertJsonPath('data.0.deliveryPhone', null)
            ->assertJsonPath('data.0.customerPhone', '9123456780');

        $this->token($owner)->patchJson("/api/v1/business/orders/{$placed->json('data.id')}/status", ['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.customerPhone', '9123456780');

        // The cook's screen needs no account number.
        $this->token($owner)->getJson('/api/v1/business/kitchen')
            ->assertOk()
            ->assertJsonPath('data.orders.0.customerPhone', null);
    }

    public function test_a_mode_the_shop_does_not_offer_is_rejected(): void
    {
        [, $business] = $this->shop();
        $customer = $this->customer();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);

        // Shop is pickup-only (unconfigured) — a dine-in order must fail.
        $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'serviceType' => 'dine_in',
        ])->assertStatus(422);
    }
}
