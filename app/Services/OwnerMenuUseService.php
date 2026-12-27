<?php

namespace App\Services;

use App\Models\Business;
use App\Models\KhataEntry;

/**
 * Pages of the owner's menu a shop is already working with. They stay in its
 * menu even when the admin keeps them under "More tools" or hides them, so
 * nobody loses sight of a khata with dues or a booked table.
 */
class OwnerMenuUseService
{
    /** @return list<string> paths of the vendor website, as in the admin's Menu position */
    public function pages(Business $business): array
    {
        $uses = [
            '/business/khata' => $this->hasKhataDues($business),
            '/business/bookings' => $business->takesTableBookings()
                || $business->tableBookings()->holding()->where('starts_at', '>=', now()->startOfDay())->exists(),
            '/business/cakes' => $business->takesCakeOrders(),
            '/business/raw-stock' => $business->rawMaterials()->where('is_active', true)->exists(),
        ];

        return array_keys(array_filter($uses));
    }

    private function hasKhataDues(Business $business): bool
    {
        return KhataEntry::query()
            ->where('business_id', $business->id)
            ->groupBy('phone')
            ->havingRaw('SUM(CASE WHEN type = ? THEN amount ELSE -amount END) > 0.009', [KhataEntry::CREDIT])
            ->select('phone')
            ->first() !== null;
    }
}
