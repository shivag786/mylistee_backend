<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\Reward;

/** "Your offer ends soon": told once, some hours before, while there is time to come. */
class OfferReminderService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** @return int how many customers were told */
    public function send(): int
    {
        $local = now((string) config('app.business_timezone'));
        if ($local->hour < (int) config('customer_offers.remind_from_hour') || $local->hour >= (int) config('customer_offers.remind_to_hour')) {
            return 0;
        }

        $before = (int) config('customer_offers.remind_before_hours');
        $sent = 0;
        Reward::query()->usable()->whereNull('reminded_at')
            ->where('expires_at', '<=', now()->addHours($before))
            // Just won: they know.
            ->where('won_at', '<=', now()->subHours($before))
            ->whereHas('customer', fn ($q) => $q->where('is_demo', false))
            ->whereHas('business', fn ($q) => $q->where('status', 'active'))
            ->with(['customer', 'business:id,name'])
            ->eachById(function (Reward $reward) use ($local, &$sent): void {
                // Taken first, so two runs at once cannot tell the customer twice.
                if (Reward::query()->whereKey($reward->id)->whereNull('reminded_at')->update(['reminded_at' => now()]) === 0) {
                    return;
                }
                try {
                    $ends = $reward->expires_at->copy()->setTimezone($local->getTimezone());
                    $this->notifications->notify(
                        $reward->customer,
                        NotificationType::OfferExpiring,
                        'Your offer ends soon ⏰',
                        "{$reward->title} at {$reward->business->name}. Use it before ".$ends->format('g:i a').($ends->isSameDay($local) ? ' today.' : ' tomorrow.'),
                        ['link' => '/wallet'],
                    );
                    $sent++;
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $sent;
    }
}
