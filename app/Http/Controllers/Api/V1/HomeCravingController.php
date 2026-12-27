<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "What are you craving?" on the home page: the dishes shops here really sell,
 * each with a real photo. Tapping one searches its word, so a word no shop has
 * a photographed dish for never shows.
 *
 * GET /home/cravings?city=&limit=
 */
class HomeCravingController extends Controller
{
    /** Search word => what the visitor reads. */
    private const WORDS = [
        'cake' => 'Cakes', 'pastry' => 'Pastries', 'momo' => 'Momos', 'pizza' => 'Pizza', 'burger' => 'Burgers',
        'samosa' => 'Samosa', 'maggi' => 'Maggi', 'coffee' => 'Coffee', 'chaat' => 'Chaat', 'dosa' => 'Dosa',
        'biryani' => 'Biryani', 'noodle' => 'Noodles', 'roll' => 'Rolls', 'sandwich' => 'Sandwiches', 'thali' => 'Thali',
        'paneer' => 'Paneer', 'shake' => 'Shakes', 'tiramisu' => 'Tiramisu', 'cup cake' => 'Cup cakes', 'ladoo' => 'Ladoo',
    ];

    public function index(Request $request): JsonResponse
    {
        $limit = max(1, min((int) $request->query('limit', 8), count(self::WORDS)));

        $dishes = Product::query()
            ->where('is_visible', true)
            ->whereNotNull('image_path')
            ->where(function ($q): void {
                foreach (array_keys(self::WORDS) as $word) {
                    $q->orWhere('name', 'like', "%{$word}%");
                }
            })
            ->whereHas('business', fn ($b) => $b
                ->where('status', BusinessStatus::Active->value)
                ->inCity((string) $request->query('city', '')))
            ->toBase()
            ->get(['name', 'image_path', 'business_id'])
            // The plainest name is the most typical dish: "Samosa", not "Samosa chaat platter".
            ->sortBy(fn ($p) => mb_strlen($p->name));

        $taken = [];
        $cravings = collect(self::WORDS)
            ->map(function (string $name, string $word) use ($dishes, &$taken): ?array {
                $found = $dishes->filter(fn ($p) => Str::contains(Str::lower($p->name), $word));
                $dish = $found->first(fn ($p) => ! isset($taken[$p->image_path]));
                if ($dish === null) {
                    return null;
                }
                $taken[$dish->image_path] = true;

                return [
                    'word' => $word,
                    'name' => $name,
                    'imageUrl' => Storage::disk('public')->url($dish->image_path),
                    'shops' => $found->unique('business_id')->count(),
                ];
            })
            ->filter()
            ->sortByDesc('shops')
            ->take($limit)
            ->values();

        return ApiResponse::success($cravings, 'Cravings.');
    }
}
