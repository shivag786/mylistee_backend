<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The web Orders page filters on the server ("cash today", dine-in, a token)
 * and pages through history, so a busy month never loads at once.
 */
class OrderFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_filter_by_payment_service_and_search_and_page(): void
    {
        $this->seed(PlanSeeder::class);
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $thali = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100, 'stock_qty' => null]);
        $item = [['type' => 'product', 'id' => $thali->uuid, 'quantity' => 1]];
        $this->withToken($owner->createToken('api')->plainTextToken);

        $this->postJson('/api/v1/business/orders', ['items' => $item, 'paid' => 'cod'])->assertCreated();
        $this->postJson('/api/v1/business/orders', ['items' => $item, 'payments' => [['method' => 'upi', 'amount' => 40], ['method' => 'cod']]])->assertCreated();
        $this->postJson('/api/v1/business/orders', ['items' => $item, 'paid' => 'upi'])->assertCreated();
        $open = $this->postJson('/api/v1/business/orders', ['items' => $item, 'customerName' => 'Ravi Kumar'])->assertCreated()->json('data');

        $all = '/api/v1/business/orders?status=all';
        $this->assertCount(2, $this->getJson("$all&payment=cash")->json('data'), 'cash outright or as part of a split');
        $this->assertCount(2, $this->getJson("$all&payment=upi")->json('data'));
        $this->assertCount(1, $this->getJson("$all&payment=unpaid")->json('data'));
        $this->assertCount(4, $this->getJson("$all&service=pickup")->json('data'));
        $this->assertCount(0, $this->getJson("$all&service=dine_in")->json('data'));
        $this->assertCount(4, $this->getJson("$all&source=counter")->json('data'));
        $this->assertCount(0, $this->getJson("$all&source=customer")->json('data'));
        $this->assertSame($open['token'], $this->getJson("$all&q=Ravi")->json('data.0.token'));
        $this->assertSame($open['token'], $this->getJson("$all&q={$open['token']}")->json('data.0.token'));

        $page = $this->getJson("$all&page=2&perPage=5")->assertOk();
        // The totals ride along (summary); the paging itself is unchanged.
        $this->assertSame(['currentPage' => 2, 'lastPage' => 1, 'perPage' => 5, 'total' => 4], array_diff_key($page->json('meta'), ['summary' => 0]));
        $this->assertSame(4, $page->json('meta.summary.orders'));

        $oldest = $this->getJson("$all&sort=oldest")->json('data');
        $this->assertSame($open['token'], end($oldest)['token']);
    }
}
