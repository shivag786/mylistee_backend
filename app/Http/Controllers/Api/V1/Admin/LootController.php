<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\LootService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Listee Loot: the admin picks the shops that show it and the language it opens in. */
class LootController extends Controller
{
    public function __construct(private readonly LootService $loot) {}

    /** GET /admin/loot */
    public function index(): JsonResponse
    {
        return $this->page('Listee Loot.');
    }

    /** PUT /admin/loot/shops { on, shops: [uuid] } or { on, all: true } */
    public function shops(Request $request): JsonResponse
    {
        $data = $request->validate([
            'on' => ['required', 'boolean'],
            'all' => ['sometimes', 'boolean'],
            'shops' => ['required_unless:all,true', 'array', 'min:1', 'max:1000'],
            'shops.*' => ['uuid', Rule::exists('businesses', 'uuid')],
        ]);
        $everyone = $request->boolean('all');
        $changed = $this->loot->switchShops($request->user(), $everyone ? null : $data['shops'], $request->boolean('on'));

        return $this->page($changed.' changed.');
    }

    /** PUT /admin/loot/language { language } */
    public function language(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['required', Rule::in(LootService::LANGUAGES)]]);
        $this->loot->setLanguage($request->user(), $data['language']);

        return $this->page('Language saved.');
    }

    private function page(string $message): JsonResponse
    {
        return ApiResponse::success(['language' => $this->loot->language(), 'shops' => $this->loot->shops()], $message);
    }
}
