<?php

namespace App\Services;

use App\Enums\BusinessStatus;
use App\Models\Business;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A shop's page as search engines and link previews see it: its own title,
 * description, photo and schema.org data. Only what the shop has is named.
 */
class ShopSeoService
{
    public function __construct(private readonly PlanAccessService $access) {}

    /**
     * For the page itself.
     *
     * @return array{title: string, description: string, image: string|null, url: string, jsonLd: array<string, mixed>, moreShops: list<array{name: string, slug: string}>}
     */
    public function head(Business $business): array
    {
        $business->loadMissing($this->relations());

        return [
            'title' => $this->title($business),
            'description' => $this->description($business),
            'image' => $this->image($business),
            'url' => $this->url($business),
            'jsonLd' => $this->jsonLd($business),
            'moreShops' => $this->moreShops($business),
        ];
    }

    /**
     * The same, with the page's words for readers that do not run JavaScript.
     *
     * @return array<string, mixed>
     */
    public function page(Business $business): array
    {
        return $this->head($business) + [
            'name' => $business->name,
            'city' => $this->city($business),
            'address' => $business->address,
            'hours' => $this->hours($business),
            'menu' => $business->products->take((int) config('seo.menu_items'))->map(function (Product $p): array {
                [$name, $price] = $p->menuPrice();

                return ['name' => $name, 'price' => round($price, 2)];
            })->values()->all(),
        ];
    }

    /** @return array<int|string, mixed> */
    private function relations(): array
    {
        return [
            'category',
            'serviceSetting',
            'liveOffers',
            'products' => fn ($q) => $q->where('is_visible', true)->orderBy('position')->latest('id')->with(['category', 'promotions']),
            'combos' => fn ($q) => $q->where('is_visible', true),
        ];
    }

    private function title(Business $business): string
    {
        $city = $this->city($business);
        $place = $city === null || Str::contains($business->name, $city, true) ? $business->name : "{$business->name}, {$city}";

        return "{$place} — ".$this->join($this->has($business)).' | '.config('app.name');
    }

    private function description(Business $business): string
    {
        $city = $this->city($business);
        $kind = $business->category?->name;
        $where = implode(' in ', array_filter([$kind === null ? null : Str::lower($kind), $city]));
        $text = $business->name.($where === '' ? '' : ($kind === null ? " in {$city}" : " ({$where})")).': see the '.$this->join($this->has($business)).'.';

        $dishes = $business->products->take((int) config('seo.dishes'))->map(fn (Product $p) => Str::limit(trim($p->name, ' .'), 40))->all();
        if ($dishes !== []) {
            $text .= ' '.($business->products->count() > count($dishes) ? implode(', ', $dishes).' and more.' : $this->join($dishes).'.');
        }

        $can = array_filter([
            ! $business->orders_paused && $this->access->orderingOpen($business) ? 'order online' : null,
            $business->takesTableBookings() ? 'book a table' : null,
            $business->takesCakeOrders() ? 'order a custom cake' : null,
        ]);

        return $can === [] ? $text : $text.' '.Str::ucfirst($this->join(array_values($can), 'or')).'.';
    }

    /** What there is to see on the page. @return list<string> */
    private function has(Business $business): array
    {
        $offers = $business->combos->contains(fn ($c) => $c->isActiveNow()) || $business->liveOffers->count() >= SpinnerService::MIN_PRIZES;

        $menu = $business->products->isNotEmpty();

        return array_values(array_filter([
            $menu ? 'menu' : null,
            $menu ? 'prices' : null,
            ! $menu && $business->address ? 'address' : null,
            ! $menu && $business->phone ? 'phone number' : null,
            $offers ? 'offers' : null,
            $business->hasHours() ? 'timings' : null,
        ])) ?: ['shop page'];
    }

    private function image(Business $business): ?string
    {
        $path = $business->cover_path ?? $business->products->first(fn (Product $p) => $p->image_path !== null)?->image_path ?? $business->logo_path;

        return $path === null ? null : Storage::disk('public')->url($path);
    }

    /** @return array<string, mixed> */
    private function jsonLd(Business $business): array
    {
        $hours = $this->hours($business);

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => config('seo.types')[Str::lower((string) $business->category?->name)] ?? 'LocalBusiness',
            '@id' => $this->url($business).'#shop',
            'name' => $business->name,
            'url' => $this->url($business),
            'image' => $this->image($business),
            'description' => $business->description,
            'telephone' => $business->phone,
            'address' => array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => $business->address,
                'addressLocality' => $this->city($business),
            ]),
            'geo' => $business->latitude === null || $business->longitude === null ? null : [
                '@type' => 'GeoCoordinates',
                'latitude' => (float) $business->latitude,
                'longitude' => (float) $business->longitude,
            ],
            'openingHoursSpecification' => $hours === null ? null : [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
                'opens' => $hours['opens'],
                'closes' => $hours['closes'],
            ],
            'aggregateRating' => $business->total_reviews > 0 ? [
                '@type' => 'AggregateRating',
                'ratingValue' => (float) $business->average_rating,
                'reviewCount' => (int) $business->total_reviews,
            ] : null,
        ]);
    }

    /** @return array{opens: string, closes: string}|null */
    private function hours(Business $business): ?array
    {
        return $business->hasHours() ? [
            'opens' => Carbon::parse((string) $business->opening_time)->format('H:i'),
            'closes' => Carbon::parse((string) $business->closing_time)->format('H:i'),
        ] : null;
    }

    /**
     * The next shops of the city, each shop pointing to others, so every one of them is
     * linked. None on a shop that keeps its customers to itself (store mode).
     *
     * @return list<array{name: string, slug: string}>
     */
    private function moreShops(Business $business): array
    {
        $city = trim((string) $business->city);
        if ($city === '' || $business->hasStoreMode()) {
            return [];
        }
        $limit = (int) config('seo.more_shops');
        $shops = fn (string $side): Collection => Business::query()->where('status', BusinessStatus::Active->value)
            ->where('city', $city)->where('id', $side, $business->id)->orderBy('id')->limit($limit)->get(['name', 'slug']);

        return $shops('>')->concat($shops('<'))->take($limit)
            ->map(fn (Business $b): array => ['name' => $b->name, 'slug' => $b->slug])->values()->all();
    }

    private function city(Business $business): ?string
    {
        $city = trim((string) $business->city);

        return $city === '' ? null : Str::title($city);
    }

    private function url(Business $business): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/').'/b/'.$business->slug;
    }

    /** "menu, prices and offers". @param  list<string>  $words */
    private function join(array $words, string $last = 'and'): string
    {
        return collect($words)->join(', ', " {$last} ");
    }
}
