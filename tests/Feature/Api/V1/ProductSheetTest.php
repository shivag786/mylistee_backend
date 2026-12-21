<?php

namespace Tests\Feature\Api\V1;

use App\Enums\FoodType;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\SimpleXlsx;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

/** Products as Excel / PDF, and the Excel uploaded back (check, then apply). */
class ProductSheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    /** @return array{0: User, 1: Business, 2: Product, 3: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point']);
        $cat = ProductCategory::create(['business_id' => $business->id, 'name' => 'Snacks', 'position' => 1]);
        $samosa = Product::factory()->create(['business_id' => $business->id, 'product_category_id' => $cat->id, 'name' => 'Samosa', 'selling_price' => 20, 'mrp' => null, 'in_stock' => true, 'is_visible' => true, 'food_type' => FoodType::Veg]);
        $tea = Product::factory()->create(['business_id' => $business->id, 'product_category_id' => $cat->id, 'name' => 'Tea', 'selling_price' => 15, 'mrp' => null, 'in_stock' => true, 'is_visible' => true, 'food_type' => FoodType::Veg]);

        return [$owner, $business, $samosa, $tea];
    }

    private function rows(string $xlsx): array
    {
        $path = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($path, $xlsx);
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        return [$xml];
    }

    public function test_excel_and_pdf_download_with_a_sealed_link(): void
    {
        [$owner, , $samosa] = $this->shop();
        $this->actingAs($owner);

        $res = $this->postJson('/api/v1/business/products/export', ['format' => 'xlsx'])->assertOk();
        $this->assertStringEndsWith('chai-point-products.xlsx', $res->json('data.filename'));
        $file = $this->get($res->json('data.url'))->assertOk();
        [$xml] = $this->rows($file->getContent());
        $this->assertStringContainsString($samosa->uuid, $xml);
        $this->assertStringContainsString('Samosa', $xml);
        $this->assertStringContainsString('Snacks', $xml);

        $pdf = $this->postJson('/api/v1/business/products/export', ['format' => 'pdf'])->assertOk();
        $out = $this->get($pdf->json('data.url'))->assertOk();
        $this->assertStringStartsWith('%PDF', $out->getContent());

        $this->get('/api/v1/products/download?key=nope')->assertStatus(410);
    }

    public function test_upload_shows_changes_first_then_applies(): void
    {
        [$owner, $business, $samosa, $tea] = $this->shop();
        $this->actingAs($owner);

        $file = (new SimpleXlsx)->sheet('Products', [
            ['ID', 'Name', 'Category', 'Price', 'MRP', 'Food type', 'In stock', 'Visible', 'Description'],
            [$samosa->uuid, 'Samosa', 'Snacks', 25, null, 'Veg', 'No', 'Yes', ''],
            [$tea->uuid, 'Tea', 'Snacks', 15, null, 'Veg', 'Yes', 'Yes', ''],
            ['', 'Cold Coffee', 'Drinks', 80, 90, 'Veg', 'Yes', 'Yes', 'Iced'],
        ])->render();
        $upload = fn () => UploadedFile::fake()->createWithContent('products.xlsx', $file);

        $check = $this->post('/api/v1/business/products/import', ['file' => $upload()], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse($check->json('data.applied'));
        $this->assertCount(1, $check->json('data.updates'));
        $this->assertSame(1, $check->json('data.unchanged'));
        $this->assertSame('Drinks (new)', $check->json('data.creates.0.category'));
        $this->assertSame(20.0, (float) $samosa->fresh()->selling_price);

        $this->post('/api/v1/business/products/import', ['file' => $upload(), 'apply' => 1], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.applied', true);
        $samosa->refresh();
        $this->assertSame(25.0, (float) $samosa->selling_price);
        $this->assertFalse($samosa->in_stock);
        $coffee = Product::where('business_id', $business->id)->where('name', 'Cold Coffee')->firstOrFail();
        $this->assertSame(80.0, (float) $coffee->selling_price);
        $this->assertSame('Drinks', $coffee->category->name);
    }

    public function test_bad_rows_block_apply_and_csv_works(): void
    {
        [$owner, , $samosa] = $this->shop();
        $this->actingAs($owner);

        $csv = "ID,Name,Price,In stock\n{$samosa->uuid},Samosa,abc,Yes\nnot-an-id,Ghost,10,Yes\n";
        $res = $this->post('/api/v1/business/products/import', [
            'file' => UploadedFile::fake()->createWithContent('p.csv', $csv), 'apply' => 1,
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse($res->json('data.applied'));
        $this->assertCount(2, $res->json('data.errors'));
        $this->assertSame(20.0, (float) $samosa->fresh()->selling_price);

        $ok = "\xEF\xBB\xBFID,Name,Price\n{$samosa->uuid},Samosa,30\n";
        $this->post('/api/v1/business/products/import', [
            'file' => UploadedFile::fake()->createWithContent('p.csv', $ok), 'apply' => 1,
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.applied', true);
        $this->assertSame(30.0, (float) $samosa->fresh()->selling_price);
    }

    public function test_other_shops_products_are_not_touched(): void
    {
        [$owner] = $this->shop();
        [, , $other] = $this->shop();
        $this->actingAs($owner);

        $csv = "ID,Name,Price\n{$other->uuid},Hacked,1\n";
        $res = $this->post('/api/v1/business/products/import', [
            'file' => UploadedFile::fake()->createWithContent('p.csv', $csv), 'apply' => 1,
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertCount(1, $res->json('data.errors'));
        $this->assertSame('Samosa', $other->fresh()->name);
    }
}
