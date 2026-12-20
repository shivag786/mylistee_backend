<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'itemType' => $this->item_type,
            // Add-ons picked with the item ("Extra cheese"); the size is in the name.
            'addons' => $this->options['addons'] ?? [],
            // The kitchen's note on this dish ("less spicy").
            'note' => $this->note,
            'unitPrice' => (float) $this->unit_price,
            'quantity' => (int) $this->quantity,
            'lineTotal' => $this->lineTotal(),
            'taxRate' => $this->tax_rate !== null ? (float) $this->tax_rate : null,
            // Which KOT took it to the kitchen (1, 2…) and when.
            'kotNo' => (int) ($this->kot_no ?? 1),
            'addedAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
