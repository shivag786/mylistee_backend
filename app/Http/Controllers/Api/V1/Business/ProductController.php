<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Enums\FoodType;
use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Product catalogue CRUD for the business owner (Phase 7.2). Every action is
 * scoped to the owner's own business. Multipart create/update (image upload);
 * updates use POST + `_method=PUT` spoofing (PHP can't parse multipart on PUT).
 */
class ProductController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly ProductService $products) {}

    /** GET /business/products */
    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);

        $products = $business->products()
            ->with(['category', 'images', 'promotions'])
            ->orderBy('position')
            ->latest('id')
            ->get();

        return ApiResponse::success(ProductResource::collection($products), 'Products retrieved.');
    }

    /** POST /business/products */
    public function store(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $this->validateData($request);

        $product = $this->products->create($business, $data, $request->file('image'), $request->user());

        return ApiResponse::success(new ProductResource($product), 'Product added.', status: 201);
    }

    /** POST /business/products/{uuid} (with _method=PUT) */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $product = $this->find($request, $uuid);
        if ($product === null) {
            return ApiResponse::error('Product not found.', status: 404);
        }

        $data = $this->validateData($request);
        $product = $this->products->update($product, $data, $request->file('image'), $request->user());

        return ApiResponse::success(new ProductResource($product), 'Product updated.');
    }

    /** DELETE /business/products/{uuid} */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $product = $this->find($request, $uuid);
        if ($product === null) {
            return ApiResponse::error('Product not found.', status: 404);
        }

        $this->products->delete($product);

        return ApiResponse::success(message: 'Product deleted.');
    }

    /** PATCH /business/products/{uuid}/toggle — quick flip of a single flag. */
    public function toggle(Request $request, string $uuid): JsonResponse
    {
        $product = $this->find($request, $uuid);
        if ($product === null) {
            return ApiResponse::error('Product not found.', status: 404);
        }

        $validated = $request->validate([
            'field' => ['required', Rule::in(['is_visible', 'in_stock', 'is_todays_special', 'is_bestseller', 'is_recommended', 'pos_favourite'])],
            'value' => ['required', 'boolean'],
        ]);

        // Back in stock with a count of zero would sell what isn't there.
        if ($validated['field'] === 'in_stock' && $validated['value'] && $product->stock_qty === 0) {
            return ApiResponse::error('Add the new stock quantity first.', status: 422);
        }

        $product->update([$validated['field'] => $validated['value']]);

        return ApiResponse::success(
            new ProductResource($product->load(['category', 'images'])),
            'Product updated.',
        );
    }

    /** PATCH /business/products/reorder */
    public function reorder(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $validated = $request->validate([
            'order' => ['required', 'array', 'min:1'],
            'order.*' => ['string'],
        ]);

        $this->products->reorder($business, $validated['order']);

        return $this->index($request);
    }

    /** POST /business/products/{uuid}/images */
    public function addImage(Request $request, string $uuid): JsonResponse
    {
        $product = $this->find($request, $uuid);
        if ($product === null) {
            return ApiResponse::error('Product not found.', status: 404);
        }

        $request->validate(['image' => ['required', 'image', 'max:4096']]);
        $image = $this->products->addGalleryImage($product, $request->file('image'));

        return ApiResponse::success(
            new ProductResource($product->fresh(['category', 'images'])),
            'Image added.',
            status: 201,
            meta: ['imageId' => $image->uuid],
        );
    }

    /** DELETE /business/products/{uuid}/images/{imageUuid} */
    public function removeImage(Request $request, string $uuid, string $imageUuid): JsonResponse
    {
        $product = $this->find($request, $uuid);
        if ($product === null) {
            return ApiResponse::error('Product not found.', status: 404);
        }

        $image = $product->images()->where('uuid', $imageUuid)->first();
        if ($image === null) {
            return ApiResponse::error('Image not found.', status: 404);
        }

        $this->products->removeGalleryImage($image);

        return ApiResponse::success(new ProductResource($product->fresh(['category', 'images'])), 'Image removed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateData(Request $request): array
    {
        // Sizes, add-ons and the discount arrive as JSON strings inside the
        // multipart form (which can't nest arrays of objects cleanly).
        foreach (['variants', 'addons', 'discount'] as $key) {
            $raw = $request->input($key);
            if (is_string($raw)) {
                $request->merge([$key => $raw === '' ? null : json_decode($raw, true)]);
            }
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'product_category_id' => ['nullable', 'string'],
            'category_name' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'ingredients' => ['nullable', 'string', 'max:1000'],
            'mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'selling_price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            // GST rate for this dish; empty = the shop's default rate.
            'tax_rate' => ['nullable', 'numeric', Rule::in([0, 0.25, 3, 5, 12, 18, 28])],
            'food_type' => ['nullable', Rule::enum(FoodType::class)],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_to' => ['nullable', 'date_format:H:i'],
            'prep_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'is_todays_special' => ['nullable', 'boolean'],
            'is_bestseller' => ['nullable', 'boolean'],
            'is_recommended' => ['nullable', 'boolean'],
            'in_stock' => ['nullable', 'boolean'],
            // Empty = don't count stock for this product.
            'stock_qty' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_visible' => ['nullable', 'boolean'],
            'image' => ['nullable', 'image', 'max:4096'],
            // A row is a type ("Fried"), a size ("Half") or both, with an optional quantity ("6 pcs").
            'variants' => ['nullable', 'array', 'max:30'],
            'variants.*.id' => ['nullable', 'string', 'max:16'],
            'variants.*.type' => ['nullable', 'string', 'max:30'],
            'variants.*.name' => ['nullable', 'required_without:variants.*.type', 'string', 'max:40'],
            'variants.*.qty' => ['nullable', 'string', 'max:20'],
            'variants.*.price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'addons' => ['nullable', 'array', 'max:20'],
            'addons.*.id' => ['nullable', 'string', 'max:16'],
            'addons.*.name' => ['required', 'string', 'max:40'],
            'addons.*.price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'discount' => ['nullable', 'array'],
            'discount.type' => ['required_with:discount', Rule::in(['percent', 'flat'])],
            'discount.value' => ['required_with:discount', 'numeric', 'min:0', 'max:9999999'],
        ]);
    }

    private function find(Request $request, string $uuid): ?Product
    {
        return $this->business($request)->products()->where('uuid', $uuid)->first();
    }
}
