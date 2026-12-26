<?php

/**
 * The spin wheel with the treasure box. The shop's own prizes come out most;
 * Listee adds "1 more spin" and coins now and then. Numbers are parts of the whole.
 */
return [
    'odds' => [
        'prize' => (int) env('SPIN_ODDS_PRIZE', 85),
        'again' => (int) env('SPIN_ODDS_AGAIN', 10),
        'coins' => (int) env('SPIN_ODDS_COINS', 5),
    ],

    // "Better luck next time", for a shop that switches it on: how many parts more it
    // takes. The first one is what switching on starts with.
    'better_luck' => ['rarely' => 5, 'sometimes' => 15],

    // Coins in the box when it is a coin box (given only while coins are on).
    'coins' => (int) env('SPIN_COINS', 15),

    // "1 more spin" at most this many times in a row; then a box comes.
    'max_again' => (int) env('SPIN_MAX_AGAIN', 1),

    // How long a locked box waits for its sign-in.
    'box_minutes' => (int) env('SPIN_BOX_MINUTES', 60),

    // A prize won on the wheel works this many hours, from the moment it is won.
    'prize_hours' => (int) env('SPIN_PRIZE_HOURS', 24),

    // A game's prize won with less than this left before the shop closes works
    // till the next closing instead: there must be time to use it.
    'min_use_minutes' => (int) env('SPIN_MIN_USE_MINUTES', 60),

    // "How many a day" for a prize. Off: a saved count is not used and not shown.
    'daily_counts' => (bool) env('SPIN_DAILY_COUNTS', false),

    // "Only 3 left today" is told from this many prizes down.
    'show_left_upto' => (int) env('SPIN_SHOW_LEFT_UPTO', 25),

    // "12 people opened a box today" is told from this many people on; with
    // fewer today, the last 7 days are counted, and below it nothing is said.
    'show_opened_from' => (int) env('SPIN_SHOW_OPENED_FROM', 5),

    // Morning reminder to shops whose wheel ran out (business time zone).
    'reminder_at' => env('SPIN_REMINDER_AT', '10:00'),
];
