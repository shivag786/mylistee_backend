<?php

/** Offers customers won, on the shop's "Customer offers" list and in their phone. */
return [
    // The shop may still give an offer this many hours after it ended.
    'give_after_hours' => (int) env('OFFER_GIVE_AFTER_HOURS', 24),

    // The customer hears that an offer ends soon this many hours before it does.
    'remind_before_hours' => (int) env('OFFER_REMIND_BEFORE_HOURS', 3),

    // Nobody is woken up: reminders go out between these hours (business time zone).
    'remind_from_hour' => (int) env('OFFER_REMIND_FROM_HOUR', 8),
    'remind_to_hour' => (int) env('OFFER_REMIND_TO_HOUR', 22),
];
