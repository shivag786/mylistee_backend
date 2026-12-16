<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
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

    public function test_only_admins_can_change_the_menu(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::BusinessOwner, 'status' => UserStatus::Active]));
        $this->putJson('/api/v1/admin/owner-menu-layout', ['groups' => []])->assertForbidden();
    }
}
