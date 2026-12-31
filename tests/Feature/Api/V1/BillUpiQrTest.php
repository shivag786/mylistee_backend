<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The shop's UPI ID in billing settings, for a pay-by-UPI QR printed on
 * unpaid bills: saved tidy, checked, and only switched on with an ID.
 */
class BillUpiQrTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    private function owner(): User
    {
        $owner = User::factory()->businessOwner()->create(['pin' => '4826']);
        Business::factory()->create(['owner_id' => $owner->id]);

        return $owner;
    }

    public function test_it_is_off_with_no_upi_id_at_first(): void
    {
        $this->actingAs($this->owner())->getJson('/api/v1/business/billing')
            ->assertOk()
            ->assertJsonPath('data.upiId', null)
            ->assertJsonPath('data.upiName', null)
            ->assertJsonPath('data.upiQrOnBill', false)
            ->assertJsonPath('data.upiQrWithAmount', true);
    }

    public function test_the_owner_saves_a_upi_id_and_turns_the_qr_on(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->putJson('/api/v1/business/billing', [
            'upiId' => '  Sharma.Dhaba@OKAXIS ', 'pin' => '4826',
            'upiName' => '  Sharma   Dhaba ',
            'upiQrOnBill' => true,
            'upiQrWithAmount' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.upiId', 'sharma.dhaba@okaxis')
            ->assertJsonPath('data.upiName', 'Sharma Dhaba')
            ->assertJsonPath('data.upiQrOnBill', true)
            ->assertJsonPath('data.upiQrWithAmount', false);

        // Other settings saved later leave the UPI ones alone.
        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['roundOff' => false])
            ->assertOk()
            ->assertJsonPath('data.upiId', 'sharma.dhaba@okaxis')
            ->assertJsonPath('data.upiQrOnBill', true);
    }

    public function test_a_wrong_upi_id_is_refused(): void
    {
        $owner = $this->owner();

        foreach (['9876543210', 'shop@', '@okaxis', 'shop name@okaxis', 'shop@1bank'] as $bad) {
            $this->actingAs($owner)->putJson('/api/v1/business/billing', ['upiId' => $bad, 'pin' => '4826'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('upiId');
        }
        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['upiId' => '9876543210@ybl', 'pin' => '4826'])->assertOk();
    }

    public function test_the_qr_needs_a_upi_id(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['upiQrOnBill' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('upiId');

        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['upiId' => 'shop@paytm', 'pin' => '4826', 'upiQrOnBill' => true])->assertOk();

        // Clearing the ID while the QR is on is refused; clearing both works.
        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['upiId' => null, 'pin' => '4826'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('upiId');
        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['upiId' => null, 'pin' => '4826', 'upiQrOnBill' => false])
            ->assertOk()
            ->assertJsonPath('data.upiId', null)
            ->assertJsonPath('data.upiQrOnBill', false);
    }
}
