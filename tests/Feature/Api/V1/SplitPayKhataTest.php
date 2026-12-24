<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\KhataEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * POS, Dec 2026: a bill paid in parts (cash + UPI, part on khata), the khata
 * book, a note per dish for the kitchen, joining and splitting bills, and the
 * waiter who took an order hearing that its food is ready.
 */
class SplitPayKhataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** @return array{0: User, 1: Business, 2: Product, 3: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'kitchen_enabled' => true]);
        $paneer = Product::factory()->create(['business_id' => $business->id, 'name' => 'Paneer Tikka', 'selling_price' => 100, 'stock_qty' => null]);
        $dosa = Product::factory()->create(['business_id' => $business->id, 'name' => 'Masala Dosa', 'selling_price' => 80, 'stock_qty' => null]);

        return [$owner, $business, $paneer, $dosa];
    }

    /** @return array{0: User, 1: BusinessStaff} */
    private function staff(User $owner, string $role): array
    {
        $phone = '98'.random_int(10000000, 99999999);
        $this->as($owner)->postJson('/api/v1/business/staff', [
            'name' => ucfirst($role).' Ravi', 'phone' => $phone, 'pin' => '4826', 'role' => $role,
        ])->assertCreated();
        $row = BusinessStaff::where('phone', $phone)->firstOrFail();

        return [$row->user, $row];
    }

    private function table(User $owner, string $label): string
    {
        $this->as($owner)->putJson('/api/v1/business/service-settings', ['modes' => ['pickup', 'dine_in'], 'defaultMode' => 'dine_in'])->assertOk();

        return $this->as($owner)->postJson('/api/v1/business/tables', ['label' => $label])->assertCreated()->json('data.id');
    }

    private function order(User $by, array $items, array $extra = [])
    {
        return $this->as($by)->postJson('/api/v1/business/orders', ['items' => $items] + $extra);
    }

    // ---- Split payment -------------------------------------------------

    public function test_a_bill_can_be_paid_part_cash_part_upi(): void
    {
        [$owner, , $paneer] = $this->shop();

        $res = $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 5]], [
            'payments' => [['method' => 'cod', 'amount' => 150], ['method' => 'upi']],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.paymentMethod', 'upi')
            ->assertJsonPath('data.paymentLabel', 'UPI ₹350 + Cash ₹150')
            ->assertJsonPath('data.paymentSplit.0.amount', 350)
            ->assertJsonPath('data.paymentSplit.1.method', 'cod');

        $report = $this->as($owner)->getJson('/api/v1/business/day-report')->assertOk();
        $pay = collect($report->json('data.payments'))->keyBy('method');
        $this->assertEquals(150, $pay['cash']['amount']);
        $this->assertEquals(350, $pay['upi']['amount']);
        $this->assertEquals(150, $report->json('data.cash.sales'));

        // Marking an open bill paid later works the same way.
        $id = $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 2]])->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", [
            'status' => 'paid', 'payments' => [['method' => 'card', 'amount' => 120], ['method' => 'cod', 'amount' => 80]],
        ])->assertOk()->assertJsonPath('data.paymentLabel', 'Card ₹120 + Cash ₹80');
    }

    public function test_parts_that_do_not_add_up_leave_no_order_behind(): void
    {
        [$owner, $business, $paneer] = $this->shop();

        $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 2]], [
            'payments' => [['method' => 'cod', 'amount' => 100], ['method' => 'upi', 'amount' => 50]],
        ])->assertStatus(422)->assertJsonValidationErrors('payments');

        $this->assertSame(0, Order::where('business_id', $business->id)->count());
    }

    // ---- Khata ---------------------------------------------------------

    public function test_part_of_a_bill_goes_on_khata_and_is_paid_back_later(): void
    {
        [$owner, $business, $paneer] = $this->shop();
        $item = [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 3]];

        // Khata needs to know whose khata.
        $this->order($owner, $item, ['payments' => [['method' => 'cod', 'amount' => 100], ['method' => 'credit']]])
            ->assertStatus(422)->assertJsonValidationErrors('customerPhone');

        $this->order($owner, $item, [
            'customerName' => 'Sharma ji', 'customerPhone' => '9876543210',
            'payments' => [['method' => 'cod', 'amount' => 100], ['method' => 'credit']],
        ])->assertCreated()->assertJsonPath('data.paymentLabel', 'Khata ₹200 + Cash ₹100');

        $this->as($owner)->getJson('/api/v1/business/khata')->assertOk()
            ->assertJsonPath('data.totalDue', 200)
            ->assertJsonPath('data.customers.0.name', 'Sharma ji')
            ->assertJsonPath('data.customers.0.balance', 200);

        // A whole bill on khata, marked paid later with the mobile given then.
        $id = $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1]])->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", [
            'status' => 'paid', 'payment_method' => 'credit', 'customerPhone' => '9876543210',
        ])->assertOk()->assertJsonPath('data.paymentLabel', 'Khata');
        $this->as($owner)->getJson('/api/v1/business/khata/9876543210')->assertOk()->assertJsonPath('data.balance', 300);

        // Not more than they owe.
        $this->as($owner)->postJson('/api/v1/business/khata/9876543210', ['type' => 'payment', 'amount' => 500, 'method' => 'cod'])
            ->assertStatus(422);
        // Cash paid back lands in today's drawer.
        $this->as($owner)->postJson('/api/v1/business/khata/9876543210', ['type' => 'payment', 'amount' => 120, 'method' => 'cod'])
            ->assertCreated()->assertJsonPath('data.balance', 180);
        $report = $this->as($owner)->getJson('/api/v1/business/day-report')->json('data');
        $this->assertEquals(120, $report['cash']['in']);
        $this->assertEquals(200 + 100, collect($report['payments'])->firstWhere('method', 'credit')['amount']);

        // A line added by hand can be taken back (and its cash with it); a bill's can't.
        $ledger = $this->as($owner)->getJson('/api/v1/business/khata/9876543210')->json('data');
        $payment = collect($ledger['entries'])->firstWhere('type', 'payment');
        $credit = collect($ledger['entries'])->firstWhere('type', 'credit');
        $this->as($owner)->deleteJson("/api/v1/business/khata/entries/{$credit['id']}")->assertStatus(422);
        $this->as($owner)->deleteJson("/api/v1/business/khata/entries/{$payment['id']}")->assertOk()->assertJsonPath('data.balance', 300);
        $this->assertEquals(0, $this->as($owner)->getJson('/api/v1/business/day-report')->json('data.cash.in'));

        // A waiter can't open the khata; a cashier can.
        [$waiter] = $this->staff($owner, 'waiter');
        $this->as($waiter)->getJson('/api/v1/business/khata')->assertForbidden();
        [$cashier] = $this->staff($owner, 'cashier');
        $this->as($cashier)->getJson('/api/v1/business/khata')->assertOk();
        $this->assertSame(2, KhataEntry::where('business_id', $business->id)->where('type', 'credit')->count());
    }

    // ---- Dish notes ------------------------------------------------------

    public function test_a_dish_carries_its_note_to_the_kitchen(): void
    {
        [$owner, , $paneer, $dosa] = $this->shop();

        $res = $this->order($owner, [
            ['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1, 'note' => '  less   spicy '],
            ['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1, 'note' => 'Jain'],
        ])->assertCreated()
            ->assertJsonPath('data.items.0.note', 'less spicy')
            ->assertJsonPath('data.items.1.note', 'Jain');

        $id = $res->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", [
            'add' => [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1, 'note' => 'no onion']],
        ])->assertOk()
            ->assertJsonPath('data.items.2.note', 'no onion')
            ->assertJsonPath('data.kitchenChanges.0.note', 'no onion');
    }

    // ---- Merge and split -----------------------------------------------

    public function test_two_tables_bills_merge_into_one(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t1 = $this->table($owner, 'T1');
        $t2 = $this->table($owner, 'T2');
        $a = $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 2]], ['serviceType' => 'dine_in', 'table' => $t1])->json('data.id');
        $b = $this->order($owner, [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1]], ['serviceType' => 'dine_in', 'table' => $t2])->json('data.id');

        $this->as($owner)->postJson("/api/v1/business/orders/{$b}/merge", ['into' => $b])->assertStatus(422);
        $this->as($owner)->postJson("/api/v1/business/orders/{$b}/merge", ['into' => $a])->assertOk()
            ->assertJsonPath('data.total', 280)
            ->assertJsonPath('data.tableLabel', 'T1-A + T2')
            ->assertJsonCount(2, 'data.items');

        $merged = Order::where('uuid', $b)->first();
        $this->assertSame('cancelled', $merged->status->value);
        $this->assertNotNull($merged->merged_into_id);
        $this->as($owner)->getJson('/api/v1/business/orders?status=cancelled')->assertJsonPath('data.0.mergedInto', Order::where('uuid', $a)->value('token'));

        // The kitchen has one card, and the day report shows no cancellation.
        $kitchen = $this->as($owner)->getJson('/api/v1/business/kitchen')->json('data');
        $this->assertCount(1, $kitchen['orders']);
        $this->as($owner)->getJson('/api/v1/business/day-report')->assertJsonPath('data.cancelled.orders', 0);

        // A merged bill can't be paid or merged again.
        $this->as($owner)->postJson("/api/v1/business/orders/{$b}/merge", ['into' => $a])->assertStatus(422);
    }

    public function test_a_bill_splits_so_two_people_pay_apart(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t1 = $this->table($owner, 'T1');
        [$waiter] = $this->staff($owner, 'waiter');
        $res = $this->order($waiter, [
            ['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 3],
            ['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1],
        ], ['serviceType' => 'dine_in', 'table' => $t1])->assertCreated();
        $id = $res->json('data.id');
        $paneerLine = $res->json('data.items.0.id');
        $dosaLine = $res->json('data.items.1.id');

        // Everything can't leave.
        $this->as($owner)->postJson("/api/v1/business/orders/{$id}/split", ['items' => [$paneerLine => 3, $dosaLine => 1]])->assertStatus(422);

        $split = $this->as($owner)->postJson("/api/v1/business/orders/{$id}/split", ['items' => [$paneerLine => 1, $dosaLine => 1]])->assertOk()->json('data');
        $this->assertEquals(200, $split['order']['total']);
        $this->assertEquals(180, $split['newOrder']['total']);
        // The part that leaves is the table's second bill.
        $this->assertSame('T1-B', $split['newOrder']['tableLabel']);
        // The waiter still owns both parts.
        $this->assertSame('Waiter Ravi', $split['newOrder']['createdBy']);

        $this->as($owner)->patchJson("/api/v1/business/orders/{$split['newOrder']['id']}/status", ['status' => 'paid', 'payment_method' => 'upi'])->assertOk();
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'paid'])->assertOk();
        $this->as($owner)->getJson('/api/v1/business/day-report')->assertJsonPath('data.sales.total', 380);
    }

    // ---- Waiter hears food is ready ------------------------------------

    public function test_the_waiter_who_took_the_order_hears_it_is_ready(): void
    {
        [$owner, $business, $paneer] = $this->shop();
        $table = $this->table($owner, '4');
        [$waiter] = $this->staff($owner, 'waiter');
        [$chef] = $this->staff($owner, 'kitchen');

        $id = $this->order($waiter, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 2]], ['serviceType' => 'dine_in', 'table' => $table])
            ->assertCreated()->assertJsonPath('data.createdBy', 'Waiter Ravi')->json('data.id');

        $this->as($chef)->patchJson("/api/v1/business/orders/{$id}/kitchen", ['status' => 'ready'])->assertOk();

        $note = $waiter->appNotifications()->latest('id')->first();
        $this->assertNotNull($note);
        $this->assertSame('🍽️ Food ready · Table 4-A', $note->title);
        $this->assertSame('ready', $note->data['kind']);
        // Only the waiter: not the chef who pressed Ready, not the owner.
        $this->assertSame(0, $chef->appNotifications()->where('title', 'like', '%Food ready%')->count());
        $this->assertSame(0, $owner->appNotifications()->where('title', 'like', '%Food ready%')->count());

        // The owner's own counter bill pings nobody.
        $own = $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1]])->json('data.id');
        $this->as($chef)->patchJson("/api/v1/business/orders/{$own}/kitchen", ['status' => 'ready'])->assertOk();
        $this->assertSame(1, $waiter->appNotifications()->where('title', 'like', '%Food ready%')->count());
    }

    public function test_kitchen_staff_can_note_changes_and_add_time_but_not_cancel(): void
    {
        [$owner, , $paneer] = $this->shop();
        [$chef] = $this->staff($owner, 'kitchen');
        $id = $this->order($owner, [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1]])->assertCreated()->json('data.id');

        $this->as($chef)->postJson("/api/v1/business/orders/{$id}/kitchen/seen")->assertOk();
        $this->as($chef)->patchJson("/api/v1/business/orders/{$id}/timer", ['addMinutes' => 5])->assertOk();
        $this->as($chef)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'cancelled'])->assertForbidden();
    }

    public function test_people_sharing_a_table_get_their_own_lettered_bills(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t5 = $this->table($owner, 'T5');
        $line = [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1]];

        $a = $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t5])->assertJsonPath('data.tableLabel', 'T5-A')->json('data.id');
        $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t5])->assertJsonPath('data.tableLabel', 'T5-B')->assertJsonPath('data.tableBill', 'B');

        // The live floor lists both bills and the letter the next one gets.
        $live = collect($this->as($owner)->getJson('/api/v1/business/tables/live')->json('data.tables'))->firstWhere('label', 'T5');
        $this->assertSame(['A', 'B'], array_column($live['live']['bills'], 'bill'));
        $this->assertSame('C', $live['live']['nextBill']);

        // A paid, the letter comes back for the next party.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$a}/status", ['status' => 'paid', 'payment_method' => 'cod'])->assertOk();
        $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t5])->assertJsonPath('data.tableLabel', 'T5-A');
    }

    public function test_table_board_stage_and_counter_favourites(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t7 = $this->table($owner, 'T7');
        $line = [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1]];
        $id = $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t7])->json('data.id');
        $stage = fn () => collect($this->as($owner)->getJson('/api/v1/business/tables/live')->json('data.tables'))->firstWhere('label', 'T7')['live'];

        // With the kitchen (if the shop uses one), then eating once ready.
        $live = $stage();
        $this->assertContains($live['stage'], ['kot', 'running']);
        if ($live['stage'] === 'kot') {
            $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/kitchen", ['status' => 'ready'])->assertOk();
            $this->assertSame('running', $stage()['stage']);
        }

        // Final bill handed over: printed.
        $this->as($owner)->postJson("/api/v1/business/orders/{$id}/final-bill", ['print' => true, 'whatsapp' => false])->assertOk()
            ->assertJsonPath('data.order.billPrintedAt', fn ($v) => $v !== null);
        $this->assertSame('printed', $stage()['stage']);
        $this->assertSame('printed', $stage()['bills'][0]['stage']);

        // More food changes the amount: the printed bill is stale.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['add' => $line])->assertOk();
        $this->assertNotSame('printed', $stage()['stage']);

        // A counter favourite: only a star for the POS.
        $this->as($owner)->patchJson("/api/v1/business/products/{$paneer->uuid}/toggle", ['field' => 'pos_favourite', 'value' => true])
            ->assertOk()->assertJsonPath('data.posFavourite', true);
    }

    public function test_more_food_goes_in_new_kots_and_taken_off_food_stays_struck_out(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t8 = $this->table($owner, 'T8');
        $res = $this->order($owner, [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 2]], ['serviceType' => 'dine_in', 'table' => $t8]);
        $id = $res->json('data.id');
        $this->assertSame(1, $res->json('data.items.0.kotNo'));
        $this->assertSame('confirmed', $res->json('data.status'));
        $dosaLine = $res->json('data.items.0.id');
        $first = (float) $res->json('data.total');

        // A new dish: KOT 2.
        $o = $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['add' => [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('data.kotCount', 2);
        $this->assertSame([1, 2], array_column($o->json('data.items'), 'kotNo'));

        // One more dosa: its own line in KOT 3, the first line untouched.
        $o = $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['quantities' => [$dosaLine => 3]])->assertOk()
            ->assertJsonPath('data.kotCount', 3);
        $lines = collect($o->json('data.items'));
        $this->assertSame(2, $lines->firstWhere('id', $dosaLine)['quantity']);
        $this->assertSame(1, $lines->firstWhere('kotNo', 3)['quantity']);

        // Taking one dosa off: kept as cancelled with the reason, out of the total.
        $before = (float) $o->json('data.total');
        $o = $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['quantities' => [$dosaLine => 1], 'cancelReason' => 'Customer said no'])->assertOk();
        $this->assertSame('Customer said no', $o->json('data.cancelledItems.0.reason'));
        $this->assertSame(1, $o->json('data.cancelledItems.0.quantity'));
        $this->assertLessThan($before, (float) $o->json('data.total'));
        $this->assertGreaterThan($first, (float) $o->json('data.total'));

        // The kitchen reads the cancel: it leaves their list, the added food stays.
        $o = $this->as($owner)->postJson("/api/v1/business/orders/{$id}/kitchen/seen")->assertOk();
        foreach ($o->json('data.kitchenChanges') ?? [] as $c) {
            $this->assertGreaterThan(0, $c['quantity']);
        }
    }

    public function test_the_cancel_kot_is_asked_once_for_all_cancelled_food(): void
    {
        [$owner, , $paneer, $dosa] = $this->shop();
        $res = $this->order($owner, [
            ['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 2],
            ['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 1],
        ], ['serviceType' => 'dine_in', 'table' => $this->table($owner, 'T8')]);
        $id = $res->json('data.id');
        [$a, $b] = array_column($res->json('data.items'), 'id');
        $url = "/api/v1/business/orders/{$id}";
        $kots = fn ($o): array => array_column($o->json('data.cancelledItems'), 'kot');

        // Two cancelled one after the other: both wait for one answer.
        $this->as($owner)->patchJson($url, ['quantities' => [$a => 1], 'askCancelKot' => true])->assertOk();
        $o = $this->as($owner)->patchJson($url, ['quantities' => [$b => 0], 'askCancelKot' => true])->assertOk();
        $this->assertSame(['ask', 'ask'], $kots($o));

        // "No": it stays answered.
        $upTo = max(array_column($o->json('data.cancelledItems'), 'at'));
        $this->as($owner)->postJson("{$url}/cancel-kot", ['printed' => false])->assertStatus(422);
        $this->assertSame(['skipped', 'skipped'], $kots($this->as($owner)->postJson("{$url}/cancel-kot", ['printed' => false, 'upTo' => $upTo])->assertOk()));

        // More cancelled later is a new question, and the old answer stays.
        $this->travel(5)->seconds();
        $o = $this->as($owner)->patchJson($url, ['add' => [['type' => 'product', 'id' => $paneer->uuid, 'quantity' => 2]]])->assertOk();
        $line = collect($o->json('data.items'))->firstWhere('kotNo', 2)['id'];
        $o = $this->as($owner)->patchJson($url, ['quantities' => [$line => 1], 'askCancelKot' => true])->assertOk();
        $this->assertSame(['skipped', 'skipped', 'ask'], $kots($o));
        $this->assertSame(['skipped', 'skipped', 'ask'], $kots($this->as($owner)->postJson("{$url}/cancel-kot", ['printed' => true, 'upTo' => $upTo])->assertOk()));
        $upTo = max(array_column($o->json('data.cancelledItems'), 'at'));
        $this->assertSame(['skipped', 'skipped', 'printed'], $kots($this->as($owner)->postJson("{$url}/cancel-kot", ['printed' => true, 'upTo' => $upTo])->assertOk()));

        // Another shop cannot answer; a cancel that does not ask has no question.
        [$other] = $this->shop();
        $this->as($other)->postJson("{$url}/cancel-kot", ['printed' => true, 'upTo' => $upTo])->assertNotFound();
        $o = $this->as($owner)->patchJson($url, ['quantities' => [$line => 0]])->assertOk();
        $this->assertNull(last($kots($o)));
    }

    public function test_a_party_at_a_shared_table_gets_a_label_and_the_board_shows_who(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t9 = $this->table($owner, 'T9');
        $line = [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1]];
        $id = $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t9, 'tableTag' => 'Seat 2', 'customerName' => 'Asha'])
            ->assertJsonPath('data.tableTag', 'Seat 2')->json('data.id');

        $bill = collect($this->as($owner)->getJson('/api/v1/business/tables/live')->json('data.tables'))->firstWhere('label', 'T9')['live']['bills'][0];
        $this->assertSame('Asha', $bill['name']);
        $this->assertSame('Seat 2', $bill['tag']);
        $this->assertFalse($bill['printed']);

        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['tableTag' => 'Window'])->assertOk()->assertJsonPath('data.tableTag', 'Window');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['tableTag' => ''])->assertOk()->assertJsonPath('data.tableTag', null);
    }

    public function test_one_party_on_two_tables_gets_one_bill(): void
    {
        [$owner, $business, $paneer, $dosa] = $this->shop();
        $t3 = $this->table($owner, 'T3');
        $t4 = $this->table($owner, 'T4');
        $t5 = $this->table($owner, 'T5');
        $line = [['type' => 'product', 'id' => $dosa->uuid, 'quantity' => 1]];
        $id = $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t3])->json('data.id');

        // Join T4: one bill "T3-A + T4"; T4 on the board points to it.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['joinTables' => [$t4]])->assertOk()
            ->assertJsonPath('data.joinedTables', ['T4'])
            ->assertJsonPath('data.tableLabel', 'T3-A + T4');
        $board = collect($this->as($owner)->getJson('/api/v1/business/tables/live')->json('data.tables'))->keyBy('label');
        $this->assertSame(['T4'], $board['T3']['live']['bills'][0]['joined']);
        $this->assertSame('busy', $board['T4']['live']['state']);
        $this->assertSame($id, $board['T4']['live']['joinedTo']['id']);
        $this->assertSame('T3-A', $board['T4']['live']['joinedTo']['name']);

        // T5 has its own bill: it can't just be joined, but "Add its bill" merges it in.
        $other = $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t5])->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['joinTables' => [$t4, $t5]])->assertStatus(422);
        $this->as($owner)->postJson("/api/v1/business/orders/{$other}/merge", ['into' => $id])->assertOk()
            ->assertJsonPath('data.joinedTables', ['T4', 'T5']);

        // Un-join T4: it is free again.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", ['joinTables' => [$t5]])->assertOk()
            ->assertJsonPath('data.joinedTables', ['T5']);
        $board = collect($this->as($owner)->getJson('/api/v1/business/tables/live')->json('data.tables'))->keyBy('label');
        $this->assertSame('free', $board['T4']['live']['state']);
        $this->assertSame('T3-A', $board['T5']['live']['joinedTo']['name']);

        // Joined from the first KOT: a new bill on T6 that also holds T4.
        $t6 = $this->table($owner, 'T6');
        $this->order($owner, $line, ['serviceType' => 'dine_in', 'table' => $t6, 'joinTables' => [$t4]])
            ->assertJsonPath('data.joinedTables', ['T4']);
    }
}
