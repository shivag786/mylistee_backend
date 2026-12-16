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
 * Shape: {groups: [{id, title, items: [{to, state: show|hide|lock}]}]}
 */
class OwnerMenuLayoutController extends Controller
{
    public const KEY = 'ownerMenu';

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
            'groups.*.items.*.state' => ['required', 'in:show,hide,lock'],
        ]);

        // One place per page, and each heading once: later repeats are dropped.
        $seenPages = [];
        $seenGroups = [];
        $groups = [];
        foreach ($data['groups'] as $group) {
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
                $items[] = ['to' => $item['to'], 'state' => $item['state']];
            }
            $groups[] = ['id' => $group['id'], 'title' => trim((string) ($group['title'] ?? '')), 'items' => $items];
        }

        $layout = $groups === [] ? null : ['groups' => $groups];
        Setting::updateOrCreate(
            ['key' => self::KEY],
            ['value' => ['value' => $layout], 'group' => 'general'],
        );

        return ApiResponse::success(['layout' => $layout]);
    }

    /** The saved layout, or null for the built-in menu. */
    public static function current(): ?array
    {
        $row = Setting::query()->where('key', self::KEY)->value('value');
        $value = is_array($row) ? ($row['value'] ?? null) : null;

        return is_array($value) && ! empty($value['groups']) ? $value : null;
    }
}
