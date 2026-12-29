<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\User;
use App\Support\BillDesign;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The shop's own layout of its printed bill. */
class BillDesignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    private function owner(): User
    {
        $owner = User::factory()->businessOwner()->create();
        Business::factory()->create(['owner_id' => $owner->id]);

        return $owner;
    }

    /** @return array<string, mixed> */
    private function line(string $k, array $more = []): array
    {
        return ['k' => $k, 't' => null, 'z' => 1, 'b' => false, 'a' => 'C', ...$more];
    }

    /** @return list<array<string, mixed>> */
    private function lines(array ...$more): array
    {
        return [...array_map(fn ($k) => $this->line($k), BillDesign::REQUIRED), ...$more];
    }

    public function test_the_standard_bill_prints_until_the_owner_saves_a_design(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->getJson('/api/v1/business/billing')->assertOk()->assertJsonPath('data.billDesign', null);

        $lines = $this->lines($this->line('second', ['t' => ' Franchise by Food of India ', 'z' => 2, 'a' => 'R']), $this->line('rule'), $this->line('rule'));
        $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => ['lines' => $lines, 'logo' => null]])
            ->assertOk()
            ->assertJsonPath('data.billDesign.lines.7', ['k' => 'second', 't' => 'Franchise by Food of India', 'z' => 2, 'b' => false, 'a' => 'R'])
            ->assertJsonPath('data.billDesign.lines.6.o', ['rate' => true, 'extra' => true, 'count' => true]);

        // Other billing settings leave it alone; null puts the standard bill back.
        $this->actingAs($owner)->putJson('/api/v1/business/billing', ['roundOff' => false])->assertOk()->assertJsonCount(10, 'data.billDesign.lines');
        $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => null])->assertOk()->assertJsonPath('data.billDesign', null);
    }

    public function test_what_a_bill_needs_cannot_be_left_out_or_typed_over(): void
    {
        $owner = $this->owner();
        foreach (BillDesign::REQUIRED as $k) {
            $lines = array_values(array_filter($this->lines(), fn ($l) => $l['k'] !== $k));
            $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => ['lines' => $lines]])
                ->assertStatus(422)->assertJsonValidationErrors('design.lines');
        }
        $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => ['lines' => $this->lines($this->line('items'))]])
            ->assertStatus(422);

        $lines = $this->lines();
        $lines[2]['t'] = 'GSTIN: 99FAKE';
        $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => ['lines' => $lines]])
            ->assertOk()->assertJsonPath('data.billDesign.lines.2.t', null);
    }

    public function test_the_logo_and_links_are_checked(): void
    {
        $owner = $this->owner();
        $save = fn (array $design) => $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => $design + ['lines' => $this->lines()]]);

        $good = ['w' => 20, 'h' => 4, 'bits' => base64_encode(str_repeat("\x0f", 12))];
        $save(['logo' => $good])->assertOk()->assertJsonPath('data.billDesign.logo', $good);
        $save(['logo' => ['bits' => base64_encode('short')] + $good])->assertStatus(422)->assertJsonValidationErrors('design.logo');
        $save(['logo' => ['w' => 4000] + $good])->assertStatus(422);
        $save(['lines' => $this->lines($this->line('review', ['u' => 'javascript:alert(1)']))])->assertStatus(422);
        $save(['lines' => $this->lines($this->line('review', ['u' => 'https://g.page/r/shop/review']))])
            ->assertOk()->assertJsonPath('data.billDesign.lines.7.u', 'https://g.page/r/shop/review');
        $this->actingAs($owner)->putJson('/api/v1/business/bill-design', [])->assertStatus(422);
    }

    public function test_every_plan_may_design_its_bill_but_staff_may_only_print_it(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->putJson('/api/v1/business/bill-design', ['design' => ['lines' => $this->lines()]])->assertOk();

        $this->assertNotContains('business.bill-design.update', collect(config('staff_permissions.permissions'))->pluck('routes')->flatten()->all());
        $this->assertNotContains('business.bill-design.update', config('staff_permissions.always'));
        $this->assertContains('business.billing.show', config('staff_permissions.always'));
    }
}
