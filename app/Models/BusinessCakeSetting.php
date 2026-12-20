<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shop's own custom-cake rules and rates. Until the owner saves their own,
 * the lists below are a sensible bakery starting point they edit.
 */
class BusinessCakeSetting extends Model
{
    public const ADVANCE_MODES = ['none', 'half', 'full'];

    public const PRICE_MODES = ['auto', 'quote'];

    public const DEFAULT_FLAVOURS = [
        ['name' => 'Chocolate', 'price' => 600, 'on' => true],
        ['name' => 'Black forest', 'price' => 550, 'on' => true],
        ['name' => 'Butterscotch', 'price' => 550, 'on' => true],
        ['name' => 'Pineapple', 'price' => 500, 'on' => true],
        ['name' => 'Vanilla', 'price' => 500, 'on' => true],
        ['name' => 'Red velvet', 'price' => 750, 'on' => true],
        ['name' => 'Rasmalai', 'price' => 900, 'on' => false],
    ];

    public const DEFAULT_WEIGHTS = [0.5, 1, 1.5, 2, 3, 4, 5];

    public const DEFAULT_STYLES = [
        ['name' => 'Fresh cream', 'price' => 0, 'perKg' => true, 'slow' => false, 'on' => true],
        ['name' => 'Semi-fondant', 'price' => 150, 'perKg' => true, 'slow' => false, 'on' => true],
        ['name' => 'Full fondant', 'price' => 250, 'perKg' => true, 'slow' => true, 'on' => true],
        ['name' => 'Photo print', 'price' => 200, 'perKg' => false, 'slow' => false, 'on' => true],
    ];

    public const DEFAULT_SHAPES = [
        ['name' => 'Round', 'price' => 0, 'on' => true],
        ['name' => 'Square', 'price' => 0, 'on' => true],
        ['name' => 'Heart', 'price' => 100, 'on' => true],
        ['name' => 'Number', 'price' => 200, 'on' => true],
        ['name' => 'Two-tier', 'price' => 400, 'on' => true],
    ];

    public const DEFAULT_EXTRAS = [
        ['name' => 'Number candle', 'price' => 30, 'on' => true],
        ['name' => 'Cake topper', 'price' => 150, 'on' => true],
        ['name' => 'Sparkle candle', 'price' => 60, 'on' => true],
        ['name' => 'Gift box', 'price' => 40, 'on' => true],
        ['name' => 'Message board', 'price' => 50, 'on' => true],
    ];

    public const DEFAULT_SLOTS = ['10:00-12:00', '12:00-14:00', '14:00-16:00', '16:00-18:00', '18:00-20:00', '20:00-22:00'];

    /** The midnight window used for "midnight delivery". */
    public const MIDNIGHT_SLOT = '23:30-00:00';

    protected $fillable = [
        'business_id', 'enabled', 'flavours', 'weights', 'eggless', 'eggless_extra', 'styles', 'shapes', 'extras',
        'lead_hours', 'slow_lead_hours', 'max_per_day', 'max_days_ahead', 'closed_dates', 'slots', 'cancel_hours',
        'advance_mode', 'advance_via', 'pickup', 'delivery', 'delivery_fee', 'midnight', 'midnight_fee', 'price_mode',
        'message_max', 'note',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'enabled' => false,
        'eggless' => true,
        'eggless_extra' => 50,
        'lead_hours' => 24,
        'slow_lead_hours' => 48,
        'max_per_day' => 15,
        'max_days_ahead' => 30,
        'cancel_hours' => 24,
        'advance_mode' => 'half',
        'advance_via' => 'listee',
        'pickup' => true,
        'delivery' => false,
        'delivery_fee' => 40,
        'midnight' => false,
        'midnight_fee' => 150,
        'price_mode' => 'auto',
        'message_max' => 40,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'flavours' => 'array',
            'weights' => 'array',
            'eggless' => 'boolean',
            'eggless_extra' => 'float',
            'styles' => 'array',
            'shapes' => 'array',
            'extras' => 'array',
            'lead_hours' => 'integer',
            'slow_lead_hours' => 'integer',
            'max_per_day' => 'integer',
            'max_days_ahead' => 'integer',
            'closed_dates' => 'array',
            'slots' => 'array',
            'cancel_hours' => 'integer',
            'pickup' => 'boolean',
            'delivery' => 'boolean',
            'delivery_fee' => 'float',
            'midnight' => 'boolean',
            'midnight_fee' => 'float',
            'message_max' => 'integer',
        ];
    }

    /** @return list<array{name: string, price: float, on: bool}> */
    public function flavourList(): array
    {
        return $this->clean($this->flavours ?? self::DEFAULT_FLAVOURS);
    }

    /** @return list<float> */
    /** "500 g" under a kilo, "1.5 kg" from a kilo up. */
    public static function weightLabel(float $w): string
    {
        if ($w > 0 && $w < 1) {
            return round($w * 1000).' g';
        }

        return rtrim(rtrim(number_format($w, 3, '.', ''), '0'), '.').' kg';
    }

    public function weightList(): array
    {
        $w = array_map('floatval', $this->weights ?? self::DEFAULT_WEIGHTS);
        sort($w);

        return array_values(array_unique($w, SORT_REGULAR));
    }

    /** @return list<array{name: string, price: float, perKg: bool, slow: bool, on: bool}> */
    public function styleList(): array
    {
        return array_map(fn ($s) => $s + ['perKg' => (bool) ($s['perKg'] ?? false), 'slow' => (bool) ($s['slow'] ?? false)],
            $this->clean($this->styles ?? self::DEFAULT_STYLES, ['perKg', 'slow']));
    }

    /** @return list<array{name: string, price: float, on: bool}> */
    public function shapeList(): array
    {
        return $this->clean($this->shapes ?? self::DEFAULT_SHAPES);
    }

    /** @return list<array{name: string, price: float, on: bool}> */
    public function extraList(): array
    {
        return $this->clean($this->extras ?? self::DEFAULT_EXTRAS);
    }

    /** @return list<string> */
    public function slotList(): array
    {
        $slots = array_values(array_filter($this->slots ?? self::DEFAULT_SLOTS, fn ($s) => is_string($s) && preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $s)));
        sort($slots);

        return $slots;
    }

    /** @return list<string> */
    public function closedDates(): array
    {
        return array_values(array_filter($this->closed_dates ?? [], fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $keep
     * @return list<array<string, mixed>>
     */
    private function clean(array $items, array $keep = []): array
    {
        $out = [];
        foreach ($items as $i) {
            $name = trim((string) ($i['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $row = ['name' => mb_substr($name, 0, 40), 'price' => round(max(0, (float) ($i['price'] ?? 0)), 2), 'on' => (bool) ($i['on'] ?? true)];
            foreach ($keep as $k) {
                $row[$k] = (bool) ($i[$k] ?? false);
            }
            $out[] = $row;
        }

        return $out;
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
