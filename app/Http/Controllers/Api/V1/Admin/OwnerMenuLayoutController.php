<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Menu position for the vendor web panel: the admin arranges the sidebar --
 * headings, which pages sit under which heading, their order, and whether
 * each page is shown, hidden or shown locked. Stored as the `ownerMenu`
 * setting and served to the web in GET /config. Empty = the built-in menu.
 *
 * Shape: {groups: [{id, title, items: [{to, state: show|hide|lock}]}],
 *         sets: [{id, name, categories: [slug], groups: [...]}]}
 * `groups` is the menu for every shop; a set is the menu for shops of its
 * categories (one category belongs to one set at most).
 */
class OwnerMenuLayoutController extends Controller
{
    public const KEY = 'ownerMenu';

    /** Shown, under "More tools", shown with a lock, or closed. */
    private const STATES = 'in:show,more,lock,hide';

    /** A shop cannot work without these: whatever is sent, they stay shown. */
    public const ALWAYS_SHOWN = [
        '/business/dashboard',
        '/business/quick-order',
        '/business/orders',
        '/business/products',
        '/business/profile',
        '/business/settings',
    ];

    /** GET /admin/owner-menu-layout */
    public function show(): JsonResponse
    {
        return ApiResponse::success(['layout' => self::current()]);
    }

    /** PUT /admin/owner-menu-layout */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'groups' => ['present', 'array', 'max:30'],
            'groups.*.id' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/i'],
            'groups.*.title' => ['nullable', 'string', 'max:40'],
            'groups.*.items' => ['present', 'array', 'max:80'],
            'groups.*.items.*.to' => ['required', 'string', 'max:120', 'regex:#^/[a-z0-9/_-]*$#i'],
            'groups.*.items.*.state' => ['required', self::STATES],
            'sets' => ['nullable', 'array', 'max:20'],
            'sets.*.id' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/i'],
            'sets.*.name' => ['nullable', 'string', 'max:40'],
            'sets.*.categories' => ['present', 'array', 'max:50'],
            'sets.*.categories.*' => ['string', 'max:80', 'regex:/^[a-z0-9_-]+$/i'],
            'sets.*.groups' => ['present', 'array', 'max:30'],
            'sets.*.groups.*.id' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/i'],
            'sets.*.groups.*.title' => ['nullable', 'string', 'max:40'],
            'sets.*.groups.*.items' => ['present', 'array', 'max:80'],
            'sets.*.groups.*.items.*.to' => ['required', 'string', 'max:120', 'regex:#^/[a-z0-9/_-]*$#i'],
            'sets.*.groups.*.items.*.state' => ['required', self::STATES],
        ]);

        $groups = self::clean($data['groups']);

        // Category menus: each category in one set only (a later repeat is dropped).
        $sets = [];
        $seenSets = [];
        $taken = [];
        foreach ($data['sets'] ?? [] as $set) {
            if (isset($seenSets[$set['id']])) {
                continue;
            }
            $seenSets[$set['id']] = true;
            $cats = [];
            foreach ($set['categories'] as $slug) {
                if (! isset($taken[$slug])) {
                    $taken[$slug] = true;
                    $cats[] = $slug;
                }
            }
            $sets[] = [
                'id' => $set['id'],
                'name' => trim((string) ($set['name'] ?? '')) ?: 'Category menu',
                'categories' => $cats,
                'groups' => self::clean($set['groups']),
            ];
        }

        $layout = $groups === [] && $sets === [] ? null : ['groups' => $groups, 'sets' => $sets];
        Setting::updateOrCreate(
            ['key' => self::KEY],
            ['value' => ['value' => $layout], 'group' => 'general'],
        );

        return ApiResponse::success(['layout' => $layout]);
    }

    /**
     * One place per page, and each heading once: later repeats are dropped.
     *
     * @param  list<array<string, mixed>>  $input
     * @return list<array{id: string, title: string, items: list<array{to: string, state: string}>}>
     */
    private static function clean(array $input): array
    {

        $seenPages = [];
        $seenGroups = [];
        $groups = [];
        foreach ($input as $group) {
            if (isset($seenGroups[$group['id']])) {
                continue;
            }
            $seenGroups[$group['id']] = true;
            $items = [];
            foreach ($group['items'] as $item) {
                if (isset($seenPages[$item['to']])) {
                    continue;
                }
                $seenPages[$item['to']] = true;
                $items[] = ['to' => $item['to'], 'state' => in_array($item['to'], self::ALWAYS_SHOWN, true) ? 'show' : $item['state']];
            }
            $groups[] = ['id' => $group['id'], 'title' => trim((string) ($group['title'] ?? '')), 'items' => $items];
        }

        return $groups;
    }

    /** The saved layout, or null for the built-in menu. */
    public static function current(): ?array
    {
        $row = Setting::query()->where('key', self::KEY)->value('value');
        $value = is_array($row) ? ($row['value'] ?? null) : null;

        return is_array($value) && (! empty($value['groups']) || ! empty($value['sets'])) ? $value : null;
    }
}
