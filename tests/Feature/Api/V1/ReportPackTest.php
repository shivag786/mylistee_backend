<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\Product;
use App\Models\User;
use App\Services\ReportPackService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Ready reports (item-wise, GST, staff, khata ageing …) as Excel and PDF. */
class ReportPackTest extends TestCase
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
    private function shopWithSales(): array
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point']);
        $product = Product::factory()->create(['business_id' => $business->id, 'name' => 'Paneer Tikka', 'selling_price' => 100, 'stock_qty' => null]);
        $bill = fn (int $qty, array $extra) => $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => $qty]],
        ] + $extra)->assertCreated();

        $bill(2, ['paid' => 'cod']);
        $bill(1, ['paid' => 'upi']);
        $bill(3, [
            'customerName' => 'Sharma ji', 'customerPhone' => '9876543210',
            'payments' => [['method' => 'cod', 'amount' => 100], ['method' => 'credit']],
        ]);
        $cancel = $bill(1, [])->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$cancel}/status", ['status' => 'cancelled', 'reason' => 'Customer left'])->assertOk();

        return [$owner, $business, $product];
    }

    private function download(User $user, string $report, string $format): string
    {
        $res = $this->as($user)->postJson('/api/v1/business/reports/pack', [
            'report' => $report, 'format' => $format, 'from' => '2026-12-10', 'to' => '2026-12-10',
        ])->assertOk();
        $this->assertStringEndsWith(".{$format}", $res->json('data.filename'));

        return $this->get($res->json('data.url'))->assertOk()->getContent();
    }

    public function test_every_report_downloads_as_excel_and_pdf(): void
    {
        [$owner] = $this->shopWithSales();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        foreach (array_keys(ReportPackService::KINDS) as $kind) {
            $xlsx = $this->download($owner, $kind, 'xlsx');
            $this->assertStringStartsWith('PK', $xlsx, "{$kind} xlsx");
            $pdf = $this->download($owner, $kind, 'pdf');
            $this->assertStringStartsWith('%PDF', $pdf, "{$kind} pdf");
        }
    }

    public function test_item_payment_and_khata_figures(): void
    {
        [, $business] = $this->shopWithSales();
        $pack = app(ReportPackService::class);

        $items = $pack->build($business, 'items', '2026-12-10', '2026-12-10');
        $this->assertSame('Paneer Tikka', $items['sections'][0]['rows'][0][0]);
        $this->assertSame(6, $items['sections'][0]['rows'][0][1]); // the cancelled bill is not counted

        $pay = $pack->build($business, 'payments', '2026-12-10', '2026-12-10');
        $this->assertSame('₹300', $pay['summary']['Cash']);
        $this->assertSame('₹100', $pay['summary']['UPI']);
        $this->assertSame('₹200', $pay['summary']['Khata']);

        $khata = $pack->build($business, 'khata', '2026-12-10', '2026-12-10');
        $this->assertSame('₹200', $khata['summary']['Total due']);
        $this->assertSame('9876543210', $khata['sections'][0]['rows'][0][1]);

        $cancels = $pack->build($business, 'discounts', '2026-12-10', '2026-12-10');
        $this->assertSame('Customer left', $cancels['sections'][1]['rows'][0][5]);
    }

    public function test_staff_without_sales_access_cannot_download(): void
    {
        [$owner] = $this->shopWithSales();
        $phone = '98'.random_int(10000000, 99999999);
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Cashier Ravi', 'phone' => $phone, 'pin' => '4826', 'role' => 'cashier'])->assertCreated();
        $cashier = BusinessStaff::where('phone', $phone)->firstOrFail()->user;

        $this->as($cashier)->postJson('/api/v1/business/reports/pack', ['report' => 'items', 'format' => 'pdf'])->assertForbidden();
        $this->get('/api/v1/reports/pack-download?key=bad')->assertStatus(410);
    }
}
