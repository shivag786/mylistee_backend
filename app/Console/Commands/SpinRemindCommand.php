<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\SpinBox;
use App\Services\GrowService;
use App\Services\OwnerAlertService;
use App\Services\SpinnerService;
use Illuminate\Console\Command;

/**
 * Spin prizes run by the day, so each morning a shop whose wheel ran out is
 * told once, with a button to put the last prizes back. Quiet after a week.
 */
class SpinRemindCommand extends Command
{
    protected $signature = 'spin:remind';

    protected $description = 'Tell shops whose spin prizes ran out to start the wheel again';

    public function handle(GrowService $grow, OwnerAlertService $alerts): int
    {
        $today = SpinnerService::today()->toDateString();
        $sent = 0;

        Business::query()->where('status', 'active')
            ->whereHas('offers', fn ($q) => $q->whereDate('ends_at', '<', $today)
                ->whereDate('ends_at', '>=', SpinnerService::today()->subDays(GrowService::AGAIN_DAYS)->toDateString()))
            ->with('owner')->each(function (Business $business) use ($grow, $alerts, $today, &$sent): void {
                try {
                    $last = $grow->lastPrizes($business);
                    if ($last->count() < SpinnerService::MIN_PRIZES || $business->offers()->live()->count() >= SpinnerService::MIN_PRIZES) {
                        return;
                    }
                    $sent += (int) ($alerts->raise(
                        $business,
                        'spin_off',
                        'Your spin wheel is off today',
                        'Customers can not spin now. Put your last '.$last->count().' prizes back in one tap.',
                        'warning',
                        ['link' => '/business/grow-sales?tab=spin'],
                        dedupeKey: "spin-off:{$today}",
                    ) !== null);
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        // Boxes nobody opened are of no use after a day.
        SpinBox::query()->whereNull('opened_at')->where('expires_at', '<', now()->subDay())->delete();
        $this->info("Reminded {$sent}.");

        return self::SUCCESS;
    }
}
