<?php

namespace App\Services;

use App\Enums\BusinessStatus;
use App\Models\Business;
use App\Models\LootPlay;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Listee Loot, the catching game: which shops show it, in which language it
 * opens, and how often it is played. Off everywhere until the admin turns it on.
 */
class LootService
{
    /** The words on the screen. The voices stay Hindi in both. */
    public const LANGUAGES = ['hi', 'en'];

    /** The most that can be caught in one play of four levels. */
    public const MAX_CAUGHT = 99;

    public function __construct(
        private readonly SettingService $settings,
        private readonly AuditService $audit,
    ) {}

    public function language(): string
    {
        $saved = (string) $this->settings->get('lootLanguage', 'hi');

        return in_array($saved, self::LANGUAGES, true) ? $saved : 'hi';
    }

    public function setLanguage(User $admin, string $language): void
    {
        $this->settings->set(['lootLanguage' => $language]);
        $this->audit->log($admin, 'loot.language', null, "Listee Loot opens in {$language}", ['language' => $language]);
    }

    /**
     * Every shop with its switch, by name. Only an active shop can be seen by customers.
     *
     * @return list<array{id: string, name: string, city: string|null, active: bool, on: bool, plays: int}>
     */
    public function shops(): array
    {
        $plays = LootPlay::query()->selectRaw('business_id, count(*) as n')->groupBy('business_id')->pluck('n', 'business_id');

        return Business::query()->orderBy('name')->get(['id', 'uuid', 'name', 'city', 'status', 'loot_enabled'])
            ->map(fn (Business $b): array => [
                'id' => $b->uuid,
                'name' => $b->name,
                'city' => $b->city,
                'active' => $b->status === BusinessStatus::Active,
                'on' => $b->loot_enabled,
                'plays' => (int) ($plays[$b->id] ?? 0),
            ])->values()->all();
    }

    /**
     * Turn the game on or off for the given shops, or for all of them (null).
     *
     * @param  list<string>|null  $uuids
     * @return int how many shops changed
     */
    public function switchShops(User $admin, ?array $uuids, bool $on): int
    {
        $changed = Business::query()
            ->when($uuids !== null, fn ($q) => $q->whereIn('uuid', $uuids))
            ->where('loot_enabled', ! $on)
            ->pluck('id');
        // Not an edit of the shop: its "last updated" stays.
        Business::query()->whereIn('id', $changed)->toBase()->update(['loot_enabled' => $on]);

        if ($changed->isNotEmpty()) {
            $one = $changed->count() === 1 ? Business::query()->find($changed->first()) : null;
            $this->audit->log($admin, $on ? 'loot.on' : 'loot.off', $one,
                'Listee Loot '.($on ? 'on' : 'off').' for '.($one->name ?? $changed->count().' shops'),
                ['businessIds' => $changed->all(), 'all' => $uuids === null]);
        }

        return $changed->count();
    }

    /**
     * What a shop's page needs to offer the game; null = not offered.
     *
     * @return array{language: string}|null
     */
    public function forShop(Business $business): ?array
    {
        return $business->loot_enabled ? ['language' => $this->language()] : null;
    }

    /** @param  array{source: string, caught: int, won: bool}  $play  validated */
    public function record(Business $business, ?User $customer, array $play): void
    {
        if (! $business->loot_enabled || $business->status !== BusinessStatus::Active) {
            throw ValidationException::withMessages(['businessSlug' => 'This game is not on at this shop.']);
        }
        LootPlay::create([...$play, 'business_id' => $business->id, 'customer_id' => $customer?->id]);
    }
}
