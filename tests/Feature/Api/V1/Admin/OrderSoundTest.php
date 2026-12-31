<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\OrderSoundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The admin picks one loud order sound for every shop. */
class OrderSoundTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin]));
    }

    public function test_every_sound_offered_has_its_file(): void
    {
        $this->admin();
        $options = $this->getJson('/api/v1/admin/settings/order-sounds')->assertOk()->json('data.options');

        $this->assertCount(5, $options);
        foreach ($options as $o) {
            $this->assertStringEndsWith("/sounds/orders/{$o['key']}.wav", $o['url']);
            $this->assertFileExists(public_path("sounds/orders/{$o['key']}.wav"));
        }
    }

    public function test_nothing_changes_until_the_admin_picks_one(): void
    {
        $this->getJson('/api/v1/config')->assertOk()
            ->assertJsonPath('data.orderSoundUrl', null)
            ->assertJsonPath('data.orderSound.key', null)
            ->assertJsonPath('data.orderSound.name', 'Short ding');
        $this->assertSame('ding', app(OrderSoundService::class)->ring());
    }

    public function test_the_picked_sound_reaches_every_shop_and_the_push(): void
    {
        $this->admin();
        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => 'siren'])->assertOk()
            ->assertJsonPath('data.current.key', 'siren');

        $this->getJson('/api/v1/config')->assertOk()
            ->assertJsonPath('data.orderSound.key', 'siren')
            ->assertJsonPath('data.orderSoundUrl', url('sounds/orders/siren.wav'));
        $this->assertSame('siren', app(OrderSoundService::class)->ring());
    }

    public function test_the_uploaded_file_is_kept_while_another_sound_is_used(): void
    {
        Storage::fake('public');
        $this->admin();
        $own = $this->postJson('/api/v1/admin/settings/order-sound', ['sound' => File::create('mine.mp3', 8, 'audio/mpeg')])
            ->assertOk()->json('data.orderSoundUrl');

        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => 'bell'])->assertOk()
            ->assertJsonPath('data.uploadedUrl', $own);
        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => null])->assertOk()
            ->assertJsonPath('data.current.url', $own);

        // A new upload is used straight away.
        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => 'bell'])->assertOk();
        $new = $this->postJson('/api/v1/admin/settings/order-sound', ['sound' => File::create('new.mp3', 8, 'audio/mpeg')])->json('data.orderSoundUrl');
        $this->getJson('/api/v1/config')->assertJsonPath('data.orderSoundUrl', $new)->assertJsonPath('data.orderSound.key', null);
    }

    public function test_only_an_admin_and_only_a_known_sound(): void
    {
        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => 'bell'])->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::BusinessOwner]));
        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => 'bell'])->assertForbidden();

        $this->admin();
        $this->putJson('/api/v1/admin/settings/order-sound', ['sound' => '../evil'])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings/order-sound', [])->assertStatus(422);
    }
}
