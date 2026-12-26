<?php

namespace App\Console\Commands;

use App\Services\OfferReminderService;
use Illuminate\Console\Command;

/** Every few minutes: customers whose offer ends soon hear of it. Each offer once, so re-runs are harmless. */
class OfferRemindCommand extends Command
{
    protected $signature = 'offers:remind';

    protected $description = 'Tell customers that an offer they won ends soon.';

    public function handle(OfferReminderService $reminders): int
    {
        $this->info("Told {$reminders->send()} customers.");

        return self::SUCCESS;
    }
}
