<?php

namespace App\Http\Resources;

use App\Enums\BusinessStatus;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Compact business for discovery lists (home / nearby / search). Mirrors the
 * frontend `Business` card type.
 *
 * @mixin Business
 */
class BusinessListItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category?->name,
            'area' => $this->address,
            'city' => $this->city,
            'coverImage' => $this->url($this->cover_path),
            // First product image (when loaded via discovery) — the card prefers
            // this over the banner. Null falls back to coverImage on the client.
            'previewImage' => $this->url($this->getAttribute('preview_image_path')),
            'logo' => $this->url($this->logo_path),
            'rating' => (float) $this->average_rating,
            'reviewCount' => $this->total_reviews,
            'offerCount' => (int) ($this->offer_count ?? 0),
            'distanceMeters' => $this->getAttribute('distance_meters'),
            'isOpen' => $this->isOpenNow(),
            // Temporarily closed by the owner until this time (null = not closed).
            'closedUntil' => $this->isTemporarilyClosed() ? $this->closed_until->toIso8601String() : null,
            'closedNote' => $this->isTemporarilyClosed() ? $this->closed_note : null,
            'ordersPaused' => (bool) $this->orders_paused || $this->ordering_approved === false,
            // For "Open · till 10 PM" on the card.
            'openingTime' => $this->opening_time,
            'closingTime' => $this->closing_time,
            'isFavorite' => (bool) $this->getAttribute('is_favorite'),
            'verified' => (bool) $this->verified,
            // Spinnable now: active shop with at least one live offer to award.
            'spinAvailable' => $this->status === BusinessStatus::Active && (int) ($this->offer_count ?? 0) > 0,
            // Recently onboarded (last 3 days) — powers the "New" badge/row.
            'isNew' => $this->created_at !== null && $this->created_at->gt(now()->subDays(3)),
            // "₹50 off above ₹499" — the shop's headline reward, or null.
            'perk' => app(\App\Services\RewardService::class)->headline($this->resource->rewardSetting),
            'status' => $this->status->value,
            // Search only: dishes here whose name matched ("Paneer momos").
            'matchedItems' => $this->whenLoaded('products', fn () => $this->products->take(3)->map(fn ($p) => [
                'id' => $p->uuid,
                'name' => $p->name,
                'price' => round((float) $p->selling_price, 2),
                'imageUrl' => $p->image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($p->image_path) : null,
            ])->values()),
        ];
    }

    private function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
