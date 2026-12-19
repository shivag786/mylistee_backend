<?php

namespace Tests\Feature\Api\V1;

use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Hidden transactions (left out of Reports & history and its files until
 * shown again) and Listee Pay (online payments, fee, what the shop gets,
 * settlement marked by the admin).
 */
class HiddenEntriesAndListeePayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-10 14:00:00', 'Asia/Kolkata'));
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

    /** @return array{0: User, 1: Business, 2: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point']);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100, 'stock_qty' => null]);

        return [$owner, $business, $product];
    }

    private function bill(User $by, Product $product, int $qty, string $paid): string
    {
        return $this->as($by)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => $qty]],
            'paid' => $paid,
        ])->assertCreated()->json('data.id');
    }

    public function test_hidden_bills_leave_the_list_totals_and_files_until_shown_again(): void
    {
        [$owner, , $product] = $this->shop();
        $a = $this->bill($owner, $product, 2, 'cod'); // 200
        $b = $this->bill($owner, $product, 1, 'upi'); // 100
        $this->as($owner)->postJson('/api/v1/business/cash-movements', ['type' => 'out', 'amount' => 50, 'reason' => 'Milk'])->assertCreated();

        $list = $this->as($owner)->getJson('/api/v1/business/reports/history')->assertOk()
            ->assertJsonPath('data.summary.sales', 300)->json('data.rows');
        $cashOut = collect($list)->firstWhere('kind', 'cash_out')['hideId'];

        $this->as($owner)->postJson('/api/v1/business/reports/hide', ['ids' => ["order:{$a}", $cashOut]])
            ->assertOk()->assertJsonPath('data.changed', 2)->assertJsonPath('data.hiddenTotal', 2);

        $this->as($owner)->getJson('/api/v1/business/reports/history')->assertOk()
            ->assertJsonPath('data.summary.sales', 100)
            ->assertJsonPath('data.summary.orders', 1)
            ->assertJsonPath('data.summary.cashOut', 0)
            ->assertJsonPath('data.hiddenTotal', 2)
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.days.0.sales', 100);

        // The Hidden transactions list has exactly those two.
        $hidden = $this->as($owner)->getJson('/api/v1/business/reports/history?hidden=1')->assertOk()
            ->assertJsonPath('data.summary.sales', 200)->json('data.rows');
        $this->assertEqualsCanonicalizing(["order:{$a}", $cashOut], array_column($hidden, 'hideId'));

        // The Excel file leaves the hidden bill out.
        $url = $this->as($owner)->postJson('/api/v1/business/reports/export', ['format' => 'xlsx'])->assertOk()->json('data.url');
        $file = $this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertOk()->getContent();
        $this->assertStringNotContainsString(Order::where('uuid', $a)->value('token'), $this->xlsxText($file));
        $this->assertStringContainsString(Order::where('uuid', $b)->value('token'), $this->xlsxText($file));

        // Shown again: back in the totals.
        $this->as($owner)->postJson('/api/v1/business/reports/hide', ['ids' => ["order:{$a}"], 'hide' => false])->assertOk()->assertJsonPath('data.changed', 1);
        $this->as($owner)->getJson('/api/v1/business/reports/history')->assertJsonPath('data.summary.sales', 300);
    }

    public function test_another_shop_cannot_hide_my_bills(): void
    {
        [$owner, , $product] = $this->shop();
        $a = $this->bill($owner, $product, 1, 'cod');
        [$other] = $this->shop();

        $this->as($other)->postJson('/api/v1/business/reports/hide', ['ids' => ["order:{$a}"]])->assertOk()->assertJsonPath('data.changed', 0);
        $this->as($owner)->getJson('/api/v1/business/reports/history')->assertJsonPath('data.summary.sales', 100);
    }

    private function onlinePayment(Business $business, float $amount, array $order = [], array $extra = []): Payment
    {
        $customer = User::factory()->create();
        $o = Order::create([
            'token' => (string) random_int(1000, 9999),
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'paid',
            'service_type' => 'pickup',
            'payment_choice' => 'online',
            'online_amount' => $amount,
            'platform_fee' => 0,
            'gateway_fee' => round($amount * 0.02, 2),
            'subtotal' => $amount,
            'total' => $amount,
            'placed_at' => now(),
            'paid_at' => now(),
            'online_paid_at' => now(),
        ] + $order);

        return Payment::create([
            'business_id' => $business->id,
            'order_id' => $o->id,
            'created_by' => $customer->id,
            'gateway_order_id' => 'order_'.$o->token,
            'gateway_payment_id' => 'pay_'.$o->token,
            'status' => PaymentStatus::Captured,
            'amount' => $amount,
            'amount_paise' => (int) round($amount * 100),
            'currency' => 'INR',
            'method' => 'upi',
            'paid_at' => now(),
        ] + $extra);
    }

    public function test_listee_pay_shows_online_payments_fee_and_settlement(): void
    {
        [$owner, $business] = $this->shop();
        $p1 = $this->onlinePayment($business, 500);
        $this->onlinePayment($business, 200);
        // The shop's own plan payment is not Listee Pay.
        Payment::create(['business_id' => $business->id, 'gateway_order_id' => 'order_PLAN', 'status' => PaymentStatus::Captured, 'amount' => 499, 'amount_paise' => 49900, 'currency' => 'INR']);

        $res = $this->as($owner)->getJson('/api/v1/business/listee-pay')->assertOk()
            ->assertJsonPath('data.period.count', 2)
            ->assertJsonPath('data.period.paid', 700)
            ->assertJsonPath('data.period.fee', 14)
            ->assertJsonPath('data.period.youGet', 686)
            ->assertJsonPath('data.summary.today.paid', 700)
            ->assertJsonPath('data.summary.pending.amount', 686);
        $this->assertSame('pending', $res->json('data.rows.0.status'));

        // The admin marks one as in the bank, with the UTR.
        $admin = User::factory()->admin()->create();
        $this->as($admin)->getJson('/api/v1/admin/listee-pay')->assertOk()->assertJsonPath('data.byShop.0.amount', 686);
        $this->as($admin)->postJson('/api/v1/admin/listee-pay/settle', ['ids' => [$p1->uuid], 'settled' => true, 'reference' => 'UTR123'])
            ->assertOk()->assertJsonPath('data.changed', 1);

        $this->as($owner)->getJson('/api/v1/business/listee-pay?status=settled')->assertOk()
            ->assertJsonPath('data.period.count', 1)
            ->assertJsonPath('data.rows.0.settlementRef', 'UTR123')
            ->assertJsonPath('data.summary.pending.amount', 196);

        // The shop can't settle its own money.
        $this->as($owner)->postJson('/api/v1/admin/listee-pay/settle', ['ids' => [$p1->uuid], 'settled' => false])->assertForbidden();

        $this->as($owner)->postJson('/api/v1/business/listee-pay/export', [])->assertOk()->assertJsonStructure(['data' => ['url', 'filename']]);
    }

    private function xlsxText(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive;
        $zip->open($path);
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $text .= (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $text;
    }
}
