<?php

/*
|--------------------------------------------------------------------------
| New-order sounds
|--------------------------------------------------------------------------
|
| The loud sounds an admin can pick from (Admin → Settings → Order alert
| sound). The files are in public/sounds/orders/{key}.wav for the web panel
| and older apps; the vendor app carries the same files by the same key, so it
| can ring with the picked sound even while it is closed. A new sound here
| plays in an app that does not have it yet only while that app is open.
|
*/

return [
    'path' => 'sounds/orders',

    // The short tone every vendor app has, used when nothing is picked.
    'fallback' => ['key' => 'ding', 'name' => 'Short ding'],

    'sounds' => [
        'bell' => ['name' => 'Shop bell', 'about' => 'Four hard strikes on a bell. Clear in a busy shop.'],
        'phone' => ['name' => 'Telephone ring', 'about' => 'Ring ring, twice. Everyone turns to look.'],
        'siren' => ['name' => 'Siren', 'about' => 'The loudest one. Good for a noisy kitchen.'],
        'beeps' => ['name' => 'Kitchen timer', 'about' => 'Quick sharp beeps, like a timer going off.'],
        'tune' => ['name' => 'Happy tune', 'about' => 'A bright tune that climbs, played twice.'],
    ],
];
