<?php

/** What search engines and link previews are told about a shop's page (ShopSeoService). */
return [
    // Dishes named in the description.
    'dishes' => 3,

    // Menu items written out for readers that do not run JavaScript.
    'menu_items' => 60,

    // Other shops of the city linked at the end of the page.
    'more_shops' => 6,

    // How long the answer is kept, in minutes.
    'keep_minutes' => 10,

    // schema.org type by category name (lower case); LocalBusiness for the rest.
    'types' => [
        'restaurant' => 'Restaurant',
        'cafe' => 'CafeOrCoffeeShop',
        'tea stall' => 'CafeOrCoffeeShop',
        'bakery' => 'Bakery',
        'fast food' => 'FastFoodRestaurant',
        'food zone' => 'FoodEstablishment',
        'juice shop' => 'FoodEstablishment',
        'sweet shop' => 'FoodEstablishment',
        'grocery' => 'GroceryStore',
    ],
];
