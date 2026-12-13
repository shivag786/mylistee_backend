<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use ZipArchive;

/**
 * Reports & history: every money entry for a period, filters (cash in / out,
 * payment method, staff), the day-by-day report with the cash count, and the
 * same as PDF and Excel files.
 */
class ReportHistoryTest extends TestCase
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
        $product = Product::factory()->create(['business_id' => $business->id, 'name' => 'Paneer Tikka', 'selling_price' => 100, 'stock_qty' => null]);

        return [$owner, $business, $product];
    }

    private function bill(User $by, Product $product, int $qty, array $extra)
    {
        return $this->as($by)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => $qty]],
        ] + $extra)->assertCreated();
    }

    /** A day of trade: cash, UPI, a split bill with khata, drawer in/out, khata paid back, a cancel. */
    private function day(User $owner, Product $product): void
    {
        $this->bill($owner, $product, 2, ['paid' => 'cod']);                       // 200 cash
        $this->bill($owner, $product, 1, ['paid' => 'upi']);                       // 100 UPI
        $this->bill($owner, $product, 3, [                                         // 100 cash + 200 khata
            'customerName' => 'Sharma ji', 'customerPhone' => '9876543210',
            'payments' => [['method' => 'cod', 'amount' => 100], ['method' => 'credit']],
        ]);
        $this->as($owner)->postJson('/api/v1/business/cash-movements', ['type' => 'in', 'amount' => 500, 'reason' => 'Change float'])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/cash-movements', ['type' => 'out', 'amount' => 150, 'reason' => 'Milk'])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/khata/9876543210', ['type' => 'payment', 'amount' => 50, 'method' => 'cod'])->assertCreated();
        $cancel = $this->bill($owner, $product, 1, [])->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$cancel}/status", ['status' => 'cancelled', 'reason' => 'Customer left'])->assertOk();
    }

    public function test_history_lists_every_money_entry_with_totals(): void
    {
        [$owner, , $product] = $this->shop();
        $this->day($owner, $product);

        $data = $this->as($owner)->getJson('/api/v1/business/reports/history?from=2026-12-10&to=2026-12-10')
            ->assertOk()->json('data');

        $this->assertSame(3, $data['summary']['orders']);
        $this->assertEquals(600, $data['summary']['sales']);
        $this->assertEquals(300, $data['summary']['byMethod']['cash']);
        $this->assertEquals(100, $data['summary']['byMethod']['upi']);
        $this->assertEquals(200, $data['summary']['byMethod']['credit']);
        // Cash in includes the 50 of khata paid back in cash.
        $this->assertEquals(550, $data['summary']['cashIn']);
        $this->assertEquals(150, $data['summary']['cashOut']);
        $this->assertEquals(700, $data['summary']['netCash']);
        $this->assertEquals(50, $data['summary']['khataReceived']);
        $this->assertSame(1, $data['summary']['cancelled']['orders']);

        // 4 sale parts + cash in + cash out + khata received + cancelled.
        $this->assertSame(8, $data['meta']['total']);
        $kinds = collect($data['rows'])->countBy('kind')->all();
        $this->assertSame(['sale' => 4, 'cash_in' => 1, 'cash_out' => 1, 'khata' => 1, 'cancelled' => 1], array_intersect_key($kinds, ['sale' => 1, 'cash_in' => 1, 'cash_out' => 1, 'khata' => 1, 'cancelled' => 1]));
        // A khata sale and a cancel are not money in.
        $this->assertEquals(300 + 100 + 500 + 50, $data['summary']['filtered']['in']);
        $this->assertEquals(150, $data['summary']['filtered']['out']);

        // Day by day: the cash the drawer should hold.
        $this->assertCount(1, $data['days']);
        $this->assertEquals(700, $data['days'][0]['expected']);
        $this->assertFalse($data['days'][0]['closed']);
    }

    public function test_filters_cash_in_out_method_and_staff(): void
    {
        [$owner, , $product] = $this->shop();
        $this->day($owner, $product);
        $get = fn (string $q) => $this->as($owner)->getJson('/api/v1/business/reports/history?from=2026-12-10&to=2026-12-10&'.$q)->assertOk()->json('data');

        $this->assertSame(['cash_in'], collect($get('kind=cash_in')['rows'])->pluck('kind')->unique()->values()->all());
        $out = $get('kind=cash_out');
        $this->assertSame(1, $out['meta']['total']);
        $this->assertSame('Milk', $out['rows'][0]['detail']);

        // The drawer: cash bills, cash in/out, khata paid in cash.
        $drawer = $get('kind=cash');
        $this->assertSame(5, $drawer['meta']['total']);
        $this->assertEquals(300 + 500 + 50, $drawer['summary']['filtered']['in']);

        $upi = $get('kind=sales&method=upi');
        $this->assertSame(1, $upi['meta']['total']);
        $this->assertEquals(100, $upi['rows'][0]['amount']);

        $khata = $get('kind=khata');
        $this->assertSame(2, $khata['meta']['total']);

        $cashier = $this->staffUser($owner, 'cashier');
        $this->bill($cashier, $product, 1, ['paid' => 'cod']);
        $byCashier = $get('staff='.$cashier->uuid);
        $this->assertSame(1, $byCashier['meta']['total']);
        $this->assertContains(['id' => $cashier->uuid, 'name' => $cashier->name], $byCashier['staff']);
    }

    public function test_day_by_day_report_carries_the_cash_count(): void
    {
        [$owner, , $product] = $this->shop();
        $this->day($owner, $product);
        $this->as($owner)->postJson('/api/v1/business/day-close', ['countedCash' => 690, 'cashLeft' => 400])->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-11 13:00:00', 'Asia/Kolkata'));
        $this->bill($owner, $product, 1, ['paid' => 'cod']);

        $days = $this->as($owner)->getJson('/api/v1/business/reports/history?from=2026-12-09&to=2026-12-11')->assertOk()->json('data.days');
        $this->assertSame(['2026-12-11', '2026-12-10', '2026-12-09'], array_column($days, 'date'));
        $this->assertTrue($days[1]['closed']);
        $this->assertEquals(690, $days[1]['counted']);
        $this->assertEquals(-10, $days[1]['difference']);
        // Next day starts with the cash left in the drawer.
        $this->assertEquals(400, $days[0]['opening']);
        $this->assertEquals(500, $days[0]['expected']);
        $this->assertSame(0, $days[2]['orders']);
    }

    public function test_pdf_and_excel_downloads(): void
    {
        [$owner, , $product] = $this->shop();
        $this->day($owner, $product);

        $link = $this->as($owner)->postJson('/api/v1/business/reports/export', ['format' => 'pdf', 'report' => 'transactions', 'from' => '2026-12-10', 'to' => '2026-12-10'])
            ->assertOk()->assertJsonPath('data.filename', 'chai-point-transactions-2026-12-10.pdf')->json('data.url');
        $this->app['auth']->forgetGuards();
        $pdf = $this->withHeaders(['Authorization' => ''])->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('Change float', $pdf->getContent());

        $daily = $this->as($owner)->postJson('/api/v1/business/reports/export', ['format' => 'pdf', 'report' => 'daily', 'from' => '2026-12-01', 'to' => '2026-12-10'])->json('data.url');
        $this->assertStringStartsWith('%PDF-1.4', $this->get($daily)->assertOk()->getContent());

        $link = $this->as($owner)->postJson('/api/v1/business/reports/export', ['format' => 'xlsx', 'from' => '2026-12-10', 'kind' => 'cash_out'])
            ->assertOk()->assertJsonPath('data.filename', 'chai-point-cash-out-2026-12-10.xlsx')->json('data.url');
        $file = $this->get($link)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($path, $file->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $this->assertStringContainsString('<sheet name="Transactions"', (string) $zip->getFromName('xl/workbook.xml'));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $this->assertStringContainsString('Milk', $sheet);
        $this->assertStringNotContainsString('Change float', $sheet);
        $zip->close();
        @unlink($path);

        $this->get('/api/v1/reports/download?key=not-a-real-key')->assertStatus(410);
        // The link stops working after 15 minutes.
        Carbon::setTestNow(now()->addMinutes(16));
        $this->get($link)->assertStatus(410);
    }

    public function test_a_cashier_without_sales_access_sees_only_the_drawer(): void
    {
        [$owner, , $product] = $this->shop();
        $this->day($owner, $product);
        $cashier = $this->staffUser($owner, 'cashier');

        $data = $this->as($cashier)->getJson('/api/v1/business/reports/history?from=2026-12-10&kind=all')->assertOk()->json('data');
        $this->assertFalse($data['full']);
        $this->assertArrayNotHasKey('sales', $data['summary']);
        $this->assertArrayNotHasKey('upi', $data['days'][0]);
        $this->assertSame([], collect($data['rows'])->where('method', '!=', 'cash')->all());

        $waiter = $this->staffUser($owner, 'waiter');
        $this->as($waiter)->getJson('/api/v1/business/reports/history')->assertForbidden();
    }

    private function staffUser(User $owner, string $role): User
    {
        $phone = '98'.random_int(10000000, 99999999);
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => ucfirst($role).' Ravi', 'phone' => $phone, 'pin' => '4826', 'role' => $role])->assertCreated();

        return BusinessStaff::where('phone', $phone)->firstOrFail()->user;
    }
}
