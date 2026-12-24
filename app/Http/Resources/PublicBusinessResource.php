<?php

namespace App\Http\Resources;

use App\Enums\ServiceType;
use App\Models\Business;
use App\Services\OrderPaymentService;
use App\Services\PlanAccessService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Public business profile shown when a customer scans the QR (document/phase/06,
 * phase/11 GET /business/{slug}). Owner-only fields (email, gst, counters) are
 * omitted. `liveOffers` (relation) becomes the spinner segments.
 *
 * @mixin Business
 */
class PublicBusinessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'category' => $this->category?->name,
            'logoUrl' => $this->url($this->logo_path),
            'coverUrl' => $this->url($this->cover_path),
            'address' => $this->address,
            'city' => $this->city,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'openingTime' => $this->opening_time,
            'closingTime' => $this->closing_time,
            'isOpen' => $this->isOpenNow(),
            // "Book a table" on the shop page — only on the shop's own page, not in lists.
            'tableBooking' => $this->when(
                $request->routeIs('businesses.show'),
                // A stall or cart has no tables, so nothing to book.
                fn () => ! $this->isCounter()
                    && $this->resource->bookingSettings()->enabled
                    && $this->resource->areas()->where('active', true)->exists(),
            ),
            // "Design your own cake" on the shop page — only on the shop's own page.
            'customCakes' => $this->when(
                $request->routeIs('businesses.show'),
                fn () => $this->resource->customCakesAvailable() && $this->resource->cakeSettings()->enabled,
            ),
            // Temporarily closed by the owner until this time (null = not closed).
            'closedUntil' => $this->isTemporarilyClosed() ? $this->closed_until->toIso8601String() : null,
            'closedNote' => $this->isTemporarilyClosed() ? $this->closed_note : null,
            // Paused by the owner, or the shop's plan has no online ordering —
            // either way the menu shows as a catalogue.
            'ordersPaused' => (bool) $this->orders_paused || $this->ordering_approved === false || ! $this->access()->orderingOpen($this->resource),
            // The same for someone who scanned a table's QR (its own switch).
            'tableOrdersPaused' => (bool) $this->table_orders_paused || $this->ordering_approved === false || ! $this->access()->orderingOpen($this->resource),
            // New shop, menu only: customers see the menu, ordering waits for Listee.
            'menuOnly' => $this->ordering_approved === false,
            // Arriving by link/QR locks the customer app to this shop (premium).
            'storeMode' => $this->hasActivePersonalLink()
                || ($this->access()->allows($this->resource, 'store_mode') && (bool) $this->currentPlan()?->hasFeature('store_mode')),
            'phone' => $this->phone,
            'website' => $this->website,
            'facebook' => $this->facebook,
            'instagram' => $this->instagram,
            'whatsapp' => $this->whatsapp,
            'averageRating' => (float) $this->average_rating,
            'totalReviews' => $this->total_reviews,
            // Follow state for the Follow button. Same rows as favourites, read
            // from the shop's side. `followers_count` is set by withCount() and
            // `is_following` by the controller, which knows the viewer.
            'followersCount' => (int) ($this->followers_count ?? 0),
            'isFollowing' => (bool) ($this->is_following ?? false),
            'gallery' => GalleryImageResource::collection($this->whenLoaded('gallery')),
            'offers' => PublicOfferResource::collection($this->whenLoaded('liveOffers')),
            'menu' => $this->buildMenu(),
            'combos' => ComboResource::collection($this->whenLoaded('combos')),
            'service' => $this->buildService(),
            'tables' => $this->buildTables(),
        ];
    }

    /**
     * Enabled fulfilment modes + delivery fee for the checkout picker (Phase 7.6).
     * Falls back to pickup-only so unconfigured shops behave exactly as before.
     *
     * @return array<string, mixed>
     */
    private function buildService(): array
    {
        $modes = array_map(fn ($t) => $t->value, $this->serviceModes());
        // Home delivery only while the shop's plan includes it.
        if (! $this->access()->allows($this->resource, 'delivery')) {
            $modes = array_values(array_filter($modes, fn ($m) => $m !== ServiceType::Delivery->value)) ?: [ServiceType::default()->value];
        }

        return [
            'modes' => $modes,
            'defaultMode' => in_array($this->serviceSetting?->default_mode, $modes, true)
                ? $this->serviceSetting->default_mode
                : $modes[0],
            'deliveryFee' => $this->deliveryFee(),
            // Effective payment options -- the shop's choice with the gateway's
            // availability already applied, so checkout never has to re-derive
            // the rule and can never offer something the server would refuse.
            'payment' => app(OrderPaymentService::class)->optionsFor($this->resource),
            // Shop type and making time, for the cart and the order screen.
            'layout' => $this->isCounter() ? 'counter' : 'tables',
            'prepMinutes' => $this->serviceSetting?->prepMinutes() ?? 15,
            'showCountdown' => (bool) ($this->serviceSetting?->show_countdown ?? true),
            'pickupLater' => (bool) ($this->serviceSetting?->pickup_later ?? true),
        ];
    }

    private function isCounter(): bool
    {
        return (bool) $this->serviceSetting?->isCounter();
    }

    private function access(): PlanAccessService
    {
        return app(PlanAccessService::class);
    }

    /**
     * Active dine-in tables the customer can pick at checkout (Phase 7.6).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildTables(): array
    {
        if (! $this->relationLoaded('tables') || $this->isCounter()) {
            return [];
        }

        return $this->tables->map(fn ($table) => [
            'id' => $table->uuid,
            'label' => $table->label,
            'capacity' => $table->capacity,
        ])->all();
    }

    /**
     * Group visible products into their menu sections for the customer menu
     * (Phase 7.4). Uncategorised products fall into a default "Menu" section.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildMenu(): array
    {
        if (! $this->relationLoaded('products')) {
            return [];
        }

        $byCategory = $this->products->groupBy('product_category_id');
        $sections = [];

        if ($this->relationLoaded('productCategories')) {
            foreach ($this->productCategories as $category) {
                $items = $byCategory->get($category->id);
                if ($items && $items->isNotEmpty()) {
                    $sections[] = [
                        'id' => $category->uuid,
                        'name' => $category->name,
                        'products' => ProductResource::collection($items),
                    ];
                }
            }
        }

        $uncategorised = $byCategory->get(null);
        if ($uncategorised && $uncategorised->isNotEmpty()) {
            $sections[] = [
                'id' => 'general',
                'name' => 'Menu',
                'products' => ProductResource::collection($uncategorised),
            ];
        }

        return $sections;
    }

    private function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
