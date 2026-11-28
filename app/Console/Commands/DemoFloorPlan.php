<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\TableBookingService;
use Illuminate\Console\Command;

/**
 * Give a shop a ready demo floor plan (café floor + rooftop) and switch table
 * booking on, so it can be shown to customers and other shop owners.
 *
 *   php artisan listee:demo-floor mansi-cafe-bakery
 *
 * Only for a shop with no areas yet — it never overwrites a real floor plan.
 */
class DemoFloorPlan extends Command
{
    protected $signature = 'listee:demo-floor {slug} {--force : replace the existing floor plan}';

    protected $description = 'Set up a demo floor plan (café floor + rooftop) and turn on table booking for a shop';

    public function handle(TableBookingService $bookings): int
    {
        $business = Business::where('slug', $this->argument('slug'))->first();
        if ($business === null) {
            $this->error('No shop with that slug.');

            return self::FAILURE;
        }
        if ($business->areas()->exists() && ! $this->option('force')) {
            $this->warn('This shop already has a floor plan. Use --force to replace it.');

            return self::FAILURE;
        }

        if ($this->option('force')) {
            // Start clean: the old plan's tables go (soft-deleted, history kept).
            $old = $business->areas()->pluck('id');
            $business->tables()->whereIn('area_id', $old)->get()->each->delete();
            \App\Models\BusinessArea::whereIn('id', $old)->delete();
        }

        $bookings->saveFloor($business, [
            ['name' => 'Café floor', 'kind' => 'indoor', 'width' => 14, 'height' => 9, 'tables' => [
                ['label' => 'W1', 'seats' => 2, 'shape' => 'couple', 'x' => 2, 'y' => 1.6, 'tags' => ['window', 'couple']],
                ['label' => 'W2', 'seats' => 2, 'shape' => 'couple', 'x' => 5, 'y' => 1.6, 'tags' => ['window']],
                ['label' => 'T3', 'seats' => 4, 'shape' => 'square', 'x' => 2.6, 'y' => 5, 'tags' => []],
                ['label' => 'T4', 'seats' => 4, 'shape' => 'square', 'x' => 6, 'y' => 5, 'tags' => []],
                ['label' => 'F5', 'seats' => 6, 'shape' => 'rect', 'x' => 10.4, 'y' => 3, 'rotation' => 90, 'tags' => ['family']],
                ['label' => 'S6', 'seats' => 4, 'shape' => 'booth', 'x' => 10.4, 'y' => 7.4, 'tags' => ['sofa', 'quiet']],
            ]],
            ['name' => 'Rooftop', 'kind' => 'rooftop', 'width' => 14, 'height' => 9, 'tables' => [
                ['label' => 'R1', 'seats' => 2, 'shape' => 'couple', 'x' => 2.2, 'y' => 2, 'tags' => ['view', 'candle-light']],
                ['label' => 'R2', 'seats' => 2, 'shape' => 'couple', 'x' => 5.4, 'y' => 2, 'tags' => ['view']],
                ['label' => 'R3', 'seats' => 4, 'shape' => 'round', 'x' => 9, 'y' => 2.6, 'tags' => ['view']],
                ['label' => 'R4', 'seats' => 8, 'shape' => 'round', 'x' => 4.4, 'y' => 6.2, 'tags' => ['party']],
                ['label' => 'R5', 'seats' => 6, 'shape' => 'rect', 'x' => 10.2, 'y' => 6.6, 'tags' => ['family']],
            ]],
        ]);

        // Add-ons: the shop's own cakes first, then the usual extras.
        $cakes = $business->products()->where('is_visible', true)
            ->where(fn ($q) => $q->where('name', 'like', '%cake%')->orWhere('name', 'like', '%forest%'))
            ->where('selling_price', '>=', 200)->orderBy('selling_price')->limit(2)->get(['name', 'selling_price']);
        $addons = $cakes->map(fn ($p) => ['name' => ucwords((string) $p->name), 'price' => (float) $p->selling_price, 'emoji' => '🎂'])->all();
        $addons[] = ['name' => 'Balloon decoration', 'price' => 499, 'emoji' => '🎈'];
        $addons[] = ['name' => 'Candle-light setup', 'price' => 299, 'emoji' => '🕯️'];
        $addons[] = ['name' => 'Flower bouquet', 'price' => 349, 'emoji' => '💐'];

        $s = $business->bookingSettings();
        $s->fill([
            'business_id' => $business->id,
            'enabled' => true,
            'auto_confirm' => true,
            'slot_minutes' => 30,
            'duration_minutes' => 90,
            'advance_mode' => 'none',
            'addons' => $addons,
            'note' => 'Tell us the occasion — we will make it special.',
        ])->save();

        $this->info("Demo floor plan ready for {$business->name}: café floor (6 tables) + rooftop (5 tables). Booking is on.");

        return self::SUCCESS;
    }
}
