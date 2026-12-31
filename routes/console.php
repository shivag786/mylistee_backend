<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduled tasks (Milestone 18). Requires one cron entry on the server:
//   * * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('app:maintenance')->dailyAt('03:00')->withoutOverlapping();

// Promotion engine auto start/stop (Phase 7.2b, 07A event-driven automation).
Schedule::command('promotions:tick')->everyMinute()->withoutOverlapping();

// Online orders whose payment never arrived (tab closed, phone died) are
// withdrawn and their coins returned. Safe even if the money lands later -- a
// late capture reinstates the order.
Schedule::command('orders:release-unpaid')->everyFiveMinutes()->withoutOverlapping();

// Birthdays and anniversaries two days out, to customers (OccasionService).
Schedule::command('occasions:remind')->dailyAt('09:00')->timezone(config('app.business_timezone'))->withoutOverlapping();

// Spin prizes run by the day: each morning, shops whose wheel ran out hear of it.
Schedule::command('spin:remind')->dailyAt(config('spin.reminder_at'))->timezone(config('app.business_timezone'))->withoutOverlapping();

// Customers whose won offer ends soon. Also called by run-queue.sh; each offer is told once.
Schedule::command('offers:remind')->everyTenMinutes()->withoutOverlapping();

// Owner alerts that depend on the time: a customer's order still waiting,
// staff not checked in, and the day's sales at the owner's summary time.
Schedule::command('pos:alerts')->everyFiveMinutes()->withoutOverlapping();

// AI Sales Manager + Customer Growth Advisor: fresh ideas every night, approved
// growth campaigns go out at their send time.
Schedule::command('ai:advisor-nightly')->dailyAt(config('ai_advisor.nightly.at', '02:30'))->timezone(config('app.business_timezone'))->withoutOverlapping(180)->runInBackground();
Schedule::command('ai:campaigns-send')->everyFiveMinutes()->withoutOverlapping();

// Shop payouts (Razorpay Route): money reaching banks and accounts being checked,
// where a webhook was missed. Also called by run-queue.sh.
Schedule::command('payouts:sync')->everyTenMinutes()->withoutOverlapping();
