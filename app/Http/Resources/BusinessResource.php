<?php

namespace App\Http\Resources;

use App\Models\Business;
use App\Services\OrderPaymentService;
use App\Services\OwnerMenuUseService;
use App\Services\PlanAccessService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Full business profile. Exposes the UUID (never the numeric id) and absolute
 * image URLs. Mirrors the frontend owner `Business` type.
 *
 * @mixin Business
 */
class BusinessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payBlocker = app(OrderPaymentService::class)->onlinePayBlocker($this->resource);

        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'ownerName' => $this->owner_name,
            'description' => $this->description,
            'category' => new BusinessCategoryResource($this->whenLoaded('category')),
            'logoUrl' => $this->url($this->logo_path),
            'coverUrl' => $this->url($this->cover_path),
            'address' => $this->address,
            'city' => $this->city,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'openingTime' => $this->opening_time,
            'closingTime' => $this->closing_time,
            'isOpen' => $this->isOpenNow(),
            // Temporarily closed by the owner until this time (null = not closed).
            'closedUntil' => $this->isTemporarilyClosed() ? $this->closed_until->toIso8601String() : null,
            'closedNote' => $this->isTemporarilyClosed() ? $this->closed_note : null,
            // Online orders off; orders from a scanned table QR off.
            'ordersPaused' => (bool) $this->orders_paused,
            'tableOrdersPaused' => (bool) $this->table_orders_paused,
            // Always true now that the owner decides; an older vendor app still reads it.
            'orderingApproved' => true,
            // The shop's plan lets customers order; without it the switches can't work.
            'orderingInPlan' => app(PlanAccessService::class)->orderingOpen($this->resource),
            // Listee Pay: the owner's switch, and what still stops it
            // (plan, gateway or bank) — null when nothing does.
            'listeePay' => ['on' => ! $this->online_pay_hidden, 'blocker' => $payBlocker],
            'storeMode' => $this->hasStoreMode(),
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'facebook' => $this->facebook,
            'instagram' => $this->instagram,
            'whatsapp' => $this->whatsapp,
            'gst' => $this->gst,
            'status' => $this->status->value,
            // A shop started in the vendor app stays hidden until set up.
            'setupComplete' => $this->setup_completed_at !== null,
            // Which vendor-app tools apply (kitchen screen for food & bakery).
            'businessType' => $this->businessType()->value,
            'kitchenEnabled' => $this->usesKitchen(),
            // Custom cakes: the admin allows it for this shop's category; the
            // owner switches taking orders on.
            'customCakes' => [
                'available' => $this->customCakesAvailable(),
                'enabled' => $this->customCakesAvailable() && (bool) $this->cakeSettings()->enabled,
            ],
            // Menu pages this shop already works with: they stay in its menu.
            'menuInUse' => app(OwnerMenuUseService::class)->pages($this->resource),
            // Can customers pay this shop online right now? The owner has Listee
            // Pay on and nothing stops it. The owner panel shows "you get
            // online ₹x" only when this is true.
            'onlinePayAvailable' => ! $this->online_pay_hidden && $payBlocker === null,
            'setupMissing' => $this->setup_completed_at !== null ? [] : $this->setupMissing(),
            'verified' => $this->verified,
            'featured' => $this->featured,
            'averageRating' => (float) $this->average_rating,
            'totalReviews' => $this->total_reviews,
            'gallery' => GalleryImageResource::collection($this->whenLoaded('gallery')),
            'qr' => new QrCodeResource($this->whenLoaded('qrCode')),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }

    private function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
