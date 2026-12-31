<?php

namespace App\Services;

/**
 * The sound a shop hears for a new order, picked once by an admin for every
 * shop: one of the built-in loud sounds, the admin's own file, or the short
 * ding when neither is set. The web panel and the vendor app both follow it.
 */
class OrderSoundService
{
    public function __construct(private readonly SettingService $settings) {}

    /** @return list<array{key: string, name: string, about: string, url: string}> */
    public function options(): array
    {
        return collect((array) config('order_sounds.sounds'))
            ->map(fn (array $sound, string $key): array => [
                'key' => $key,
                'name' => $sound['name'],
                'about' => $sound['about'],
                'url' => $this->url($key),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys((array) config('order_sounds.sounds'));
    }

    /**
     * What plays now. `key` is null for the admin's own file and for the ding.
     *
     * @return array{key: string|null, name: string, url: string|null}
     */
    public function current(): array
    {
        $key = $this->settings->get('orderSoundKey');
        if (is_string($key) && in_array($key, $this->keys(), true)) {
            return ['key' => $key, 'name' => (string) config("order_sounds.sounds.{$key}.name"), 'url' => $this->url($key)];
        }
        $own = $this->settings->get('orderSoundUrl');

        return filled($own)
            ? ['key' => null, 'name' => 'Your own sound', 'url' => (string) $own]
            : ['key' => null, 'name' => (string) config('order_sounds.fallback.name'), 'url' => null];
    }

    /** Null goes back to the admin's own file, or the ding without one. */
    public function choose(?string $key): void
    {
        $this->settings->set(['orderSoundKey' => $key]);
    }

    /** The sound a closed vendor app rings with: only one it carries itself. */
    public function ring(): string
    {
        return $this->current()['key'] ?? (string) config('order_sounds.fallback.key');
    }

    private function url(string $key): string
    {
        return url(config('order_sounds.path')."/{$key}.wav");
    }
}
