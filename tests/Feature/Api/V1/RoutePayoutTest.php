<?php

namespace Tests\Feature\Api\V1;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessPayoutAccount;
use App\Models\CakeOrder;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\Payouts\RouteService;
use App\Services\Payouts\RouteSettings;
use App\Services\SettingService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Razorpay Route: the shop's share of every online payment goes straight to
 * its own bank, cake money waits until the cake is handed over, and a refund
 * takes the shop's share back first. Also the quick (photo + note) cake order,
 * paying the cake balance online and the customer's tab counts.
 */
class RoutePayoutTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'rzp_test_secret';

    private const WEBHOOK_SECRET = 'whsec_test';

    /** Razorpay orders created so far in a test, so each gets its own id. */
    private int $orders = 0;

    /** @var array<string, int> gateway order id => amount */
    private array $amounts = [];

    /** Razorpay refuses transfers while this is on. */
    private bool $transferFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Asia/Kolkata'));
        config([
            'razorpay.key_id' => 'rzp_test_key',
            'razorpay.key_secret' => self::KEY_SECRET,
            'razorpay.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        app(SettingService::class)->set(['customerFeePercent' => 2]);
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

    private function routeOn(float $keep = 3): void
    {
        app(RouteSettings::class)->update(['enabled' => true, 'keepPercent' => $keep]);
    }

    /** A fake Razorpay: orders get their own ids, payments echo them back. */
    private function fakeRazorpay(string $activation = 'under_review'): void
    {
        Http::fake(function (HttpRequest $request) use ($activation) {
            $url = $request->url();
            $method = $request->method();
            if (str_ends_with($url, '/v2/accounts')) {
                return Http::response(['id' => 'acc_SHOP1', 'status' => 'created']);
            }
            if (str_ends_with($url, '/stakeholders')) {
                return Http::response(['id' => 'sth_SHOP1']);
            }
            if (preg_match('#/v2/accounts/[^/]+/products(/[^/]+)?$#', $url)) {
                return Http::response(['id' => 'acc_prd_SHOP1', 'product_name' => 'route', 'activation_status' => $method === 'POST' ? 'needs_clarification' : $activation, 'requirements' => []]);
            }
            if (str_ends_with($url, '/transfers')) {
                return $this->transferFails
                    ? Http::response(['error' => ['description' => 'Linked account is not active']], 400)
                    : Http::response(['entity' => 'collection', 'count' => 1, 'items' => [['id' => 'trf_'.substr(md5($url), 0, 8), 'status' => 'pending', 'on_hold' => $request['transfers'][0]['on_hold']]]]);
            }
            if (str_contains($url, '/v1/transfers/')) {
                return Http::response(['id' => basename($url), 'on_hold' => false]);
            }
            if (str_ends_with($url, '/refund')) {
                return Http::response(['id' => 'rfnd_1', 'status' => 'processed']);
            }
            if (str_ends_with($url, '/v1/orders')) {
                $id = 'order_T'.(++$this->orders);
                $this->amounts[$id] = (int) $request['amount'];

                return Http::response(['id' => $id, 'amount' => $request['amount'], 'currency' => 'INR', 'receipt' => $request['receipt'], 'status' => 'created']);
            }
            if (preg_match('#/v1/payments/(pay_T(\d+))$#', $url, $m)) {
                $orderId = 'order_T'.$m[2];

                return Http::response(['id' => $m[1], 'order_id' => $orderId, 'amount' => $this->amounts[$orderId] ?? 0, 'status' => 'captured', 'method' => 'upi']);
            }

            return Http::response(['error' => ['description' => 'not faked: '.$url]], 404);
        });
    }

    /** Pay Razorpay order N (as Checkout would) and verify at $verifyUrl. */
    private function payAndVerify(User $customer, string $verifyUrl, int $n): void
    {
        $this->as($customer)->postJson($verifyUrl, [
            'razorpayOrderId' => "order_T{$n}",
            'razorpayPaymentId' => "pay_T{$n}",
            'razorpaySignature' => hash_hmac('sha256', "order_T{$n}|pay_T{$n}", self::KEY_SECRET),
        ])->assertOk();
    }

    private function webhook(array $payload): TestResponse
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body)->assertOk();
    }

    /** @return array{0: User, 1: Business, 2: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active']);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 200]);

        return [$owner, $business, $product];
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
    }

    private function activeAccount(Business $business): BusinessPayoutAccount
    {
        return BusinessPayoutAccount::create([
            'business_id' => $business->id, 'account_id' => 'acc_SHOP1', 'product_id' => 'acc_prd_SHOP1', 'status' => 'activated',
            'legal_name' => 'Asha Bakers', 'business_type' => 'proprietorship', 'contact_name' => 'Asha', 'email' => 'asha@example.com',
            'phone' => '9876543210', 'street' => '12 Sadar Bazar', 'city' => 'Jhansi', 'state' => 'UTTAR PRADESH', 'postal_code' => '284001',
            'bank_last4' => '6789', 'ifsc' => 'SBIN0001234', 'beneficiary_name' => 'Asha Bakers', 'activated_at' => now(),
        ]);
    }

    /** @return array<string, string> */
    private function bankForm(): array
    {
        return [
            'legalName' => 'Asha Bakers', 'businessType' => 'proprietorship', 'subcategory' => 'bakeries',
            'contactName' => 'Asha Verma', 'email' => 'asha@example.com', 'phone' => '9876543210',
            'street' => '12 Sadar Bazar', 'city' => 'Jhansi', 'state' => 'Uttar Pradesh', 'postalCode' => '284001',
            'pan' => 'ABCPV1234K',
            'accountNumber' => '123456789', 'accountNumber_confirmation' => '123456789',
            'ifsc' => 'sbin0001234', 'beneficiaryName' => 'Asha Bakers',
        ];
    }

    private function placeOrder(User $customer, Business $business, Product $product): TestResponse
    {
        return $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
            'paymentChoice' => 'online',
        ]);
    }

    // ------------------------------------------------------- the bank account

    public function test_owner_adds_the_bank_account_and_online_opens_once_razorpay_activates_it(): void
    {
        [$owner, $business, $product] = $this->shop();

        // Route still off: nothing to set up yet, and online works as before.
        $this->as($owner)->postJson('/api/v1/business/payout-account', $this->bankForm())
            ->assertUnprocessable()->assertJsonValidationErrors('account');
        $this->placeOrder($this->customer(), $business, $product)->assertCreated();

        $this->routeOn();
        $this->fakeRazorpay('under_review');
        $this->as($owner)->getJson('/api/v1/business/payout-account')->assertOk()
            ->assertJsonPath('data.routeOn', true)->assertJsonPath('data.account', null)
            ->assertJsonPath('data.suggested.legalName', $business->name);
        // With Route on, a shop takes online payments only into its own account.
        $this->placeOrder($this->customer(), $business, $product)
            ->assertUnprocessable()->assertJsonValidationErrors('paymentChoice');

        $form = $this->bankForm();
        $form['accountNumber_confirmation'] = '000';
        $this->as($owner)->postJson('/api/v1/business/payout-account', $form)->assertUnprocessable()->assertJsonValidationErrors('accountNumber');

        $this->as($owner)->postJson('/api/v1/business/payout-account', $this->bankForm())->assertOk()
            ->assertJsonPath('data.account.status', 'under_review')
            ->assertJsonPath('data.account.bankLast4', '6789')
            ->assertJsonPath('data.account.ifsc', 'SBIN0001234')
            ->assertJsonPath('data.account.panLast4', '234K');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/accounts')
            && $r['type'] === 'route' && $r['profile']['category'] === 'food' && $r['profile']['subcategory'] === 'bakeries'
            && $r['reference_id'] === 'shop_'.$business->id && ! isset($r['legal_info']));
        // A personal PAN goes with the owner.
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/stakeholders') && $r['kyc']['pan'] === 'ABCPV1234K');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/products/acc_prd_SHOP1')
            && $r['settlements']['account_number'] === '123456789' && $r['settlements']['ifsc_code'] === 'SBIN0001234' && $r['tnc_accepted'] === true);
        // Only the last four digits are kept.
        $this->assertDatabaseMissing('business_payout_accounts', ['bank_last4' => '123456789']);

        $this->placeOrder($this->customer(), $business, $product)->assertUnprocessable();

        // Razorpay activates the account.
        $this->webhook(['event' => 'product.route.activated', 'account_id' => 'acc_SHOP1', 'payload' => ['merchant_product' => ['entity' => [
            'id' => 'acc_prd_SHOP1', 'merchant_id' => 'acc_SHOP1', 'activation_status' => 'activated',
        ]]]])->assertJsonPath('data.result', 'route_account');
        $this->assertTrue(BusinessPayoutAccount::first()->active());
        $this->placeOrder($this->customer(), $business, $product)->assertCreated();

        // Afterwards only the bank account can change.
        $this->as($owner)->postJson('/api/v1/business/payout-account', [
            'accountNumber' => '5550001111', 'accountNumber_confirmation' => '5550001111', 'ifsc' => 'HDFC0000001', 'beneficiaryName' => 'Asha Verma',
        ])->assertOk()->assertJsonPath('data.account.bankLast4', '1111')->assertJsonPath('data.account.legalName', 'Asha Bakers');
    }

    public function test_staff_never_see_the_bank_account(): void
    {
        [, $business] = $this->shop();
        $waiter = User::factory()->create(['role' => 'staff']);
        $business->staff()->create(['user_id' => $waiter->id, 'name' => 'W', 'phone' => '9811111111', 'role' => 'manager', 'permissions' => ['take_orders', 'bookings', 'cakes'], 'active' => true]);

        $this->as($waiter)->getJson('/api/v1/business/payout-account')->assertForbidden();
        $this->as($waiter)->postJson('/api/v1/business/payout-account', $this->bankForm())->assertForbidden();
    }

    // ------------------------------------------------------------ transfers

    public function test_an_online_order_sends_the_shop_its_share_and_a_cancel_takes_it_back(): void
    {
        $this->routeOn(3);
        $this->fakeRazorpay();
        [$owner, $business, $product] = $this->shop();
        $this->activeAccount($business);
        $customer = $this->customer();

        $uuid = $this->placeOrder($customer, $business, $product)->assertCreated()->json('data.id');
        $this->as($customer)->postJson("/api/v1/orders/{$uuid}/payment")->assertOk();
        $this->payAndVerify($customer, "/api/v1/orders/{$uuid}/payment/verify", 1);

        // ₹204 charged (₹4 convenience fee stays with Listee); the shop gets 97% of ₹200.
        $payment = Payment::whereNotNull('order_id')->first();
        $this->assertSame('pending', $payment->transfer_status);
        $this->assertEquals(194.00, (float) $payment->transfer_amount);
        $this->assertFalse($payment->transfer_on_hold);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_T1/transfers')
            && $r['transfers'][0]['account'] === 'acc_SHOP1' && $r['transfers'][0]['amount'] === 19400 && $r['transfers'][0]['on_hold'] === false);

        // Razorpay reports it settled.
        $this->webhook(['event' => 'transfer.processed', 'payload' => ['transfer' => ['entity' => ['id' => $payment->transfer_id, 'status' => 'processed']]]])
            ->assertJsonPath('data.result', 'route_transfer');
        $this->assertSame('processed', $payment->fresh()->transfer_status);
        $this->as($owner)->getJson('/api/v1/business/payout-account')->assertJsonPath('data.paidOut.total', 194);

        // The shop cancels: the refund takes the shop's share back first.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'cancelled'])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_T1/refund') && $r['reverse_all'] === true);
        $this->assertSame('reversed', $payment->fresh()->transfer_status);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
    }

    public function test_an_advance_is_held_until_the_shop_completes_the_order(): void
    {
        $this->routeOn(3);
        $this->fakeRazorpay();
        [$owner, $business, $product] = $this->shop();
        $this->activeAccount($business);
        $business->serviceSetting()->create([
            'modes' => ['pickup'], 'default_mode' => 'pickup', 'delivery_fee' => 0,
            'payment_mode' => 'partial', 'partial_percent' => 50, 'cod_enabled' => true,
        ]);
        $customer = $this->customer();

        $uuid = $this->placeOrder($customer, $business, $product)->assertCreated()->json('data.id');
        $this->as($customer)->postJson("/api/v1/orders/{$uuid}/payment")->assertOk();
        $this->payAndVerify($customer, "/api/v1/orders/{$uuid}/payment/verify", 1);

        $payment = Payment::whereNotNull('order_id')->first();
        $this->assertTrue($payment->transfer_on_hold, 'an advance waits for the order to finish');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_T1/transfers') && $r['transfers'][0]['on_hold'] === true);

        // Accepted and made: still held. The rest paid at the counter: it goes.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertTrue($payment->fresh()->transfer_on_hold);
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'paid', 'payment_method' => 'cod'])->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->assertFalse($payment->fresh()->transfer_on_hold);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/v1/transfers/'.$payment->transfer_id) && $r['on_hold'] === false);
    }

    public function test_money_waits_while_the_shop_is_checked_and_goes_once_it_is_active(): void
    {
        $this->routeOn();
        [, $business] = $this->shop();
        $acc = $this->activeAccount($business);
        $acc->update(['status' => 'under_review']);
        $payment = Payment::create([
            'business_id' => $business->id, 'gateway' => 'razorpay', 'gateway_order_id' => 'order_W', 'gateway_payment_id' => 'pay_W',
            'status' => PaymentStatus::Captured, 'amount' => 500, 'amount_paise' => 50000, 'currency' => 'INR',
        ]);

        $this->fakeRazorpay('activated');
        $this->transferFails = true;
        app(RouteService::class)->afterCapture($payment, 500);
        $this->assertSame('waiting', $payment->fresh()->transfer_status);
        $this->assertEquals(485.00, (float) $payment->fresh()->transfer_amount);

        // Activated, but the first try fails: it is marked so the admin can retry.
        $this->webhook(['event' => 'product.route.activated', 'account_id' => 'acc_SHOP1', 'payload' => ['merchant_product' => ['entity' => [
            'id' => 'acc_prd_SHOP1', 'activation_status' => 'activated',
        ]]]]);
        $this->assertSame('failed', $payment->fresh()->transfer_status);
        $this->assertStringContainsString('not active', (string) $payment->fresh()->transfer_error);

        $this->transferFails = false;
        $admin = User::factory()->admin()->create();
        $this->as($admin)->getJson('/api/v1/admin/payouts')->assertOk()
            ->assertJsonPath('data.totals.waiting', 485)->assertJsonPath('data.transfers.0.status', 'failed');
        $this->as($admin)->postJson("/api/v1/admin/payouts/transfers/{$payment->uuid}/retry")->assertOk()
            ->assertJsonPath('data.transfers.0.status', 'pending');
        $this->assertNotNull($payment->fresh()->transfer_id);

        // The admin can change Listee's share; shops can't reach this.
        $this->as($admin)->putJson('/api/v1/admin/payouts/settings', ['keepPercent' => 2.5])->assertOk()
            ->assertJsonPath('data.settings.keepPercent', 2.5);
        $this->as($business->owner)->getJson('/api/v1/admin/payouts')->assertForbidden();
    }

    // ---------------------------------------------------------------- cakes

    /** A bakery taking cakes with a 50% advance, its bank account active. */
    private function cakeShop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $category = BusinessCategory::factory()->create(['business_type' => 'bakery']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active', 'category_id' => $category->id]);
        $this->as($owner)->putJson('/api/v1/business/cakes/settings', [
            'enabled' => true, 'maxPerDay' => 5, 'advanceMode' => 'half', 'delivery' => true, 'deliveryFee' => 40,
        ])->assertOk();

        return [$owner, $business->fresh()];
    }

    private function cakeOrder(Business $business, User $customer, array $over = []): TestResponse
    {
        return $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", array_merge([
            'flavour' => 'Chocolate', 'weight' => 1, 'date' => '2026-12-03', 'slot' => '16:00-18:00', 'fulfilment' => 'pickup',
            'name' => 'Asha', 'phone' => '9876543210',
        ], $over), ['Accept' => 'application/json']);
    }

    public function test_cake_money_is_held_until_handover_and_the_balance_can_be_paid_online(): void
    {
        $this->routeOn(3);
        $this->fakeRazorpay();
        [$owner, $business] = $this->cakeShop();
        $this->activeAccount($business);
        $customer = $this->customer();

        $id = $this->cakeOrder($business, $customer)->assertCreated()->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 1000])->assertOk()
            ->assertJsonPath('data.advanceAmount', 500);

        // The advance, online: booked, and the shop's share held.
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay")->assertOk()->assertJsonPath('data.checkout.amount', 50000);
        $this->payAndVerify($customer, "/api/v1/cake-orders/{$id}/verify", 1);
        $advance = Payment::where('purpose', 'cake_order')->first();
        $this->assertNotNull($advance, 'the cake payment keeps its order');
        $this->assertSame(PaymentStatus::Captured, $advance->status);
        $this->assertTrue($advance->transfer_on_hold);
        // ₹500 less the Listee Pay fee: 3% (₹15) + 18% GST on it (₹2.70).
        $this->assertEquals(482.30, (float) $advance->transfer_amount);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_T1/transfers') && $r['transfers'][0]['on_hold'] === true);

        // The rest, online too, before pickup.
        $this->as($customer)->getJson("/api/v1/cake-orders/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.balance', 500)->assertJsonPath('data.payBalanceOnline', true);
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay", ['part' => 'balance'])->assertOk()
            ->assertJsonPath('data.checkout.amount', 50000)->assertJsonPath('data.checkout.description', 'Cake balance · C-101');
        $this->payAndVerify($customer, "/api/v1/cake-orders/{$id}/verify", 2);
        $this->as($customer)->getJson("/api/v1/cake-orders/{$id}")->assertOk()
            ->assertJsonPath('data.balancePaid', true)->assertJsonPath('data.balance', 0)->assertJsonMissingPath('data.payBalanceOnline');
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay", ['part' => 'balance'])->assertUnprocessable();
        $balance = Payment::where('purpose', 'cake_balance')->first();
        $this->assertTrue($balance->transfer_on_hold);

        // Handed over: both payments go on to the shop.
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'complete', 'method' => 'cash'])->assertOk()
            ->assertJsonPath('data.balanceMethod', 'online');
        $this->assertFalse($advance->fresh()->transfer_on_hold);
        $this->assertFalse($balance->fresh()->transfer_on_hold);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/v1/transfers/'.$advance->transfer_id) && $r['on_hold'] === false);
    }

    public function test_a_shop_cancel_refunds_advance_and_balance_and_takes_the_shop_share_back(): void
    {
        $this->routeOn();
        $this->fakeRazorpay();
        [$owner, $business] = $this->cakeShop();
        $this->activeAccount($business);
        $customer = $this->customer();
        $id = $this->cakeOrder($business, $customer)->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 800])->assertOk();
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay")->assertOk();
        $this->payAndVerify($customer, "/api/v1/cake-orders/{$id}/verify", 1);
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay", ['part' => 'balance'])->assertOk();
        $this->payAndVerify($customer, "/api/v1/cake-orders/{$id}/verify", 2);

        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'cancel', 'reason' => 'Oven broke'])->assertOk()
            ->assertJsonPath('data.advanceStatus', 'refunded')->assertJsonPath('data.balanceMethod', 'refunded');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_T1/refund') && $r['reverse_all'] === true);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_T2/refund') && $r['reverse_all'] === true);
        $this->assertSame(2, Payment::where('transfer_status', 'reversed')->count());
    }

    public function test_quick_cake_order_with_just_a_photo_and_the_shop_fills_in_the_rest(): void
    {
        [$owner, $business] = $this->cakeShop();
        $customer = $this->customer();
        $quick = ['mode' => 'quick', 'flavour' => '', 'weight' => '', 'date' => '2026-12-03', 'slot' => '16:00-18:00',
            'fulfilment' => 'pickup', 'name' => 'Asha', 'phone' => '9876543210'];

        // Nothing to go on: a photo or a few words are needed.
        $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", $quick, ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('note');

        $res = $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", $quick + [
            'people' => 10, 'photos' => [UploadedFile::fake()->image('cake.jpg', 1200, 900)],
        ], ['Accept' => 'application/json'])->assertCreated();
        $res->assertJsonPath('data.kind', 'quick')->assertJsonPath('data.estimate', 0)->assertJsonPath('data.needsQuote', true)
            ->assertJsonPath('data.summary', 'Cake from your photo, for 10 people')->assertJsonPath('data.serves', '10 people')
            ->assertJsonMissingPath('data.flavour')->assertJsonMissingPath('data.weight');
        $id = $res->json('data.id');

        // The shop prices it and notes what it will make.
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", [
            'action' => 'accept', 'price' => 900, 'flavour' => 'Pineapple', 'weight' => 1,
        ])->assertOk()->assertJsonPath('data.summary', '1 kg Pineapple cake')->assertJsonPath('data.advanceAmount', 450);

        // A note alone is fine too; the normal six-step order still needs a flavour.
        $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", $quick + ['note' => 'Spiderman cake, blue and red', 'date' => '2026-12-04'],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.summary', 'Cake from your note');
        $this->cakeOrder($business, $customer, ['flavour' => '', 'date' => '2026-12-04'])->assertUnprocessable()->assertJsonValidationErrors('flavour');
        $this->assertSame(2, CakeOrder::where('kind', 'quick')->count());
    }

    public function test_customer_tab_counts(): void
    {
        [, $business] = $this->cakeShop();
        $customer = $this->customer();
        $this->cakeOrder($business, $customer)->assertCreated();

        $this->as($customer)->getJson('/api/v1/my/order-counts')->assertOk()
            ->assertJsonPath('data.cakes', 1)->assertJsonPath('data.hasCakes', true)
            ->assertJsonPath('data.orders', 0)->assertJsonPath('data.bookings', 0)->assertJsonPath('data.hasBookings', false);
    }
}
