<?php

/**
 * Food Tower: the tap-to-stack games on a shop's page. The games are the same
 * in every shop; the shop only chooses the prizes and for how long. Spin & win
 * is the fourth game and keeps its own rules (config/spin.php).
 */
return [
    // Shops that have the games: their slugs, comma separated. "*" = every shop.
    // A shop named here has the game zone on its page at all times; one that is in by
    // "*" only while a game or the wheel has a prize, so no page opens with a shut zone.
    'shops' => array_values(array_filter(array_map('trim', explode(',', (string) env('GAMES_SHOPS', ''))))),

    // In the order customers meet them. `safe`: layers => coins a player keeps
    // even after losing. The shop can put a prize of its own on each of them too;
    // it comes instead of the coins.
    // `min_seconds`: a win quicker than this was not played.
    'levels' => [
        'burger' => ['name' => 'Burger Tower', 'goal' => 10, 'safe' => [5 => 10], 'min_seconds' => 7],
        'icecream' => ['name' => 'Ice Cream Tower', 'goal' => 12, 'safe' => [5 => 15], 'min_seconds' => 8],
        'cake' => ['name' => 'Birthday Cake', 'goal' => 15, 'safe' => [5 => 15, 10 => 30], 'min_seconds' => 9],
    ],

    // How long the shop can run a game, in hours: a day, two, a week, a month. Or its
    // own start and end, up to `max_days` long.
    'hours' => [24, 48, 168, 720],
    'max_days' => 100,

    // Prizes the shop can put on one layer (or on finishing), and how many of the
    // finishing ones a winner is shown (the winner takes one).
    'max_prizes' => 5,
    'show' => [1, 2, 3],

    // Dishes in one combo prize.
    'combo_items' => ['min' => 2, 'max' => 5],

    // A prize works till the shop closes on the day this many hours after it was
    // won, so there is time to come back.
    'prize_hours' => (int) env('GAMES_PRIZE_HOURS', 48),

    // How long a finished game waits for its player to sign in.
    'play_minutes' => (int) env('GAMES_PLAY_MINUTES', 60),
];
