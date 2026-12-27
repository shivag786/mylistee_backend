<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Api\V1\Admin\OwnerMenuLayoutController;
use App\Models\Business;
use App\Models\KhataEntry;
use App\Models\RawMaterial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerMenuLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_arranges_the_vendor_menu_and_config_serves_it(): void
    {
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('data.ownerMenu', null);

        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]));
        $this->getJson('/api/v1/admin/owner-menu-layout')->assertOk()->assertJsonPath('data.layout', null);

        $this->putJson('/api/v1/admin/owner-menu-layout', ['groups' => [
            ['id' => 'home', 'title' => '', 'items' => [['to' => '/business/dashboard', 'state' => 'show']]],
            ['id' => 'money', 'title' => 'Money', 'items' => [
                ['to' => '/business/cash', 'state' => 'show'],
                ['to' => '/business/reels', 'state' => 'hide'],
                ['to' => '/business/cash', 'state' => 'lock'], // repeat dropped
                ['to' => '/business/khata', 'state' => 'lock'],
            ]],
            ['id' => 'money', 'title' => 'Again', 'items' => []], // repeat heading dropped
        ]])->assertOk()->assertJsonCount(2, 'data.layout.groups');

        $menu = $this->getJson('/api/v1/config')->assertOk()->json('data.ownerMenu');
        $this->assertSame('Money', $menu['groups'][1]['title']);
        $this->assertSame(['/business/cash', '/business/reels', '/business/khata'], array_column($menu['groups'][1]['items'], 'to'));
        $this->assertSame('lock', $menu['groups'][1]['items'][2]['state']);

        // Bad state is refused; an empty list goes back to the built-in menu.
        $this->putJson('/api/v1/admin/owner-menu-layout', ['groups' => [
            ['id' => 'x', 'title' => 'X', 'items' => [['to' => '/business/cash', 'state' => 'maybe']]],
        ]])->assertStatus(422);
        $this->putJson('/api/v1/admin/owner-menu-layout', ['groups' => []])->assertOk()->assertJsonPath('data.layout', null);
        $this->getJson('/api/v1/config')->assertJsonPath('data.ownerMenu', null);
    }

    public function test_category_menus_are_saved_one_category_per_set(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]));
        $menu = fn (string $to) => [['id' => 'home', 'title' => '', 'items' => [['to' => $to, 'state' => 'show']]]];

        $this->putJson('/api/v1/admin/owner-menu-layout', [
            'groups' => [],
            'sets' => [
                ['id' => 'food', 'name' => 'Restaurants', 'categories' => ['restaurant', 'hotel'], 'groups' => $menu('/business/quick-order')],
                ['id' => 'cafe', 'name' => '', 'categories' => ['cafe', 'hotel'], 'groups' => $menu('/business/pos')],
            ],
        ])->assertOk();

        $layout = $this->getJson('/api/v1/config')->json('data.ownerMenu');
        $this->assertSame([], $layout['groups']);
        $this->assertSame(['restaurant', 'hotel'], $layout['sets'][0]['categories']);
        $this->assertSame(['cafe'], $layout['sets'][1]['categories']); // hotel already taken
        $this->assertSame('Category menu', $layout['sets'][1]['name']);
        $this->assertSame('/business/pos', $layout['sets'][1]['groups'][0]['items'][0]['to']);

        $this->putJson('/api/v1/admin/owner-menu-layout', ['groups' => [], 'sets' => []])->assertOk()->assertJsonPath('data.layout', null);
    }

    public function test_pages_a_shop_needs_stay_shown_and_the_rest_can_go_under_more_tools(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]));
        $items = fn (string $state) => array_map(
            fn (string $to) => ['to' => $to, 'state' => $state],
            [...OwnerMenuLayoutController::ALWAYS_SHOWN, '/business/raw-stock'],
        );
        $layout = $this->putJson('/api/v1/admin/owner-menu-layout', [
            'groups' => [['id' => 'home', 'title' => '', 'items' => $items('hide')]],
            'sets' => [['id' => 'b', 'name' => 'Bakery', 'categories' => ['bakery'], 'groups' => [['id' => 'home', 'title' => '', 'items' => $items('more')]]]],
        ])->assertOk()->json('data.layout');

        $states = array_count_values(array_column($layout['groups'][0]['items'], 'state'));
        $this->assertSame(['show' => 6, 'hide' => 1], $states);
        $this->assertSame('more', $layout['sets'][0]['groups'][0]['items'][6]['state']);
    }

    public function test_a_shop_is_told_which_pages_it_already_works_with(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $shop = Business::factory()->create(['owner_id' => $owner->id]);
        Sanctum::actingAs($owner);
        $inUse = fn () => $this->getJson('/api/v1/business/profile')->assertOk()->json('data.menuInUse');
        $this->assertSame([], $inUse());

        $khata = fn (string $type, float $amount) => KhataEntry::create(['business_id' => $shop->id, 'phone' => '9000000001', 'name' => 'A', 'type' => $type, 'amount' => $amount]);
        $khata(KhataEntry::CREDIT, 100);
        $this->assertSame(['/business/khata'], $inUse());
        $khata(KhataEntry::PAYMENT, 100);
        $this->assertSame([], $inUse());

        RawMaterial::create(['business_id' => $shop->id, 'name' => 'Milk', 'unit' => 'l', 'stock_qty' => 5]);
        $this->assertSame(['/business/raw-stock'], $inUse());
    }

    public function test_only_admins_can_change_the_menu(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::BusinessOwner, 'status' => UserStatus::Active]));
        $this->putJson('/api/v1/admin/owner-menu-layout', ['groups' => []])->assertForbidden();
    }
}
