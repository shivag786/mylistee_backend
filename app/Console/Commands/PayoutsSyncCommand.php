<?php

namespace App\Console\Commands;

use App\Services\Payouts\RouteService;
use Illuminate\Console\Command;

/**
 * Asks Razorpay where shops' money and accounts stand, in case a webhook was
 * missed: transfers reaching a bank, accounts being checked, failed sends.
 */
class PayoutsSyncCommand extends Command
{
    protected $signature = 'payouts:sync';

    protected $description = 'Update shop payouts and bank accounts from Razorpay Route.';

    public function handle(RouteService $route): int
    {
        $r = $route->sync();
        $this->info("Accounts {$r['accounts']}, transfers {$r['transfers']}, sent again {$r['retried']}.");

        return self::SUCCESS;
    }
}
