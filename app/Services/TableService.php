<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessArea;
use App\Models\BusinessTable;

/**
 * Owns dining-table CRUD for a business. Tables are optional — a shop with none
 * still takes dine-in orders "to the waiter". Each table's QR is derived from the
 * public profile URL, so nothing image-related is stored here.
 */
class TableService
{
    /** Same limit as the floor plan editor. */
    public const MAX_AREAS = 12;

    /** Tables closer than this (in floor plan units) would overlap. */
    private const TABLE_GAP = 2.0;

    public function create(Business $business, string $label, ?int $capacity = null, ?BusinessArea $area = null): BusinessTable
    {
        $next = (int) $business->tables()->max('sort_order');

        $table = $business->tables()->create([
            'label' => $label,
            'capacity' => $capacity,
            'sort_order' => $next + 1,
            'status' => 'active',
        ]);

        return $area === null ? $table : $this->place($table, $area);
    }

    /**
     * Put a table in a place (null: "Other"). It gets a free spot on that
     * place's floor plan, so booking and the plan editor can draw it too.
     */
    public function place(BusinessTable $table, ?BusinessArea $area): BusinessTable
    {
        if ($table->area_id !== $area?->id) {
            [$x, $y] = $area === null ? [null, null] : $this->freeSpot($area);
            $table->update(['area_id' => $area?->id, 'pos_x' => $x, 'pos_y' => $y]);
        }

        return $table->setRelation('area', $area);
    }

    /** The place with this name, added when new; null when the shop is at its limit. */
    public function addArea(Business $business, string $name, string $kind): ?BusinessArea
    {
        $areas = $business->areas()->get();
        $same = $areas->first(fn (BusinessArea $a) => mb_strtolower($a->name) === mb_strtolower($name));
        if ($same !== null) {
            if (! $same->active) {
                $same->update(['active' => true]);
            }

            return $same;
        }
        if ($areas->count() >= self::MAX_AREAS) {
            return null;
        }

        return $business->areas()->create([
            'name' => $name,
            'kind' => $kind,
            'width' => 12,
            'height' => 8,
            'sort_order' => (int) $areas->max('sort_order') + 1,
            'active' => true,
        ]);
    }

    /** @return array{float, float} The first gap, row by row; the middle when the plan is full. */
    private function freeSpot(BusinessArea $area): array
    {
        $taken = $area->tables()->whereNotNull('pos_x')->whereNotNull('pos_y')->get(['pos_x', 'pos_y']);
        for ($y = 1.5; $y <= $area->height - 1; $y += self::TABLE_GAP) {
            for ($x = 1.5; $x <= $area->width - 1; $x += self::TABLE_GAP) {
                if (! $taken->contains(fn ($t) => abs($t->pos_x - $x) < self::TABLE_GAP && abs($t->pos_y - $y) < self::TABLE_GAP)) {
                    return [$x, $y];
                }
            }
        }

        return [$area->width / 2, $area->height / 2];
    }

    public function update(BusinessTable $table, string $label, ?int $capacity, string $status): BusinessTable
    {
        $table->update([
            'label' => $label,
            'capacity' => $capacity,
            'status' => $status,
        ]);

        return $table->fresh();
    }

    public function delete(BusinessTable $table): void
    {
        $table->delete();
    }

    /**
     * Persist a new order for the tables by their uuids.
     *
     * @param  array<int, string>  $uuids
     */
    public function reorder(Business $business, array $uuids): void
    {
        foreach (array_values($uuids) as $position => $uuid) {
            $business->tables()->where('uuid', $uuid)->update(['sort_order' => $position + 1]);
        }
    }
}
