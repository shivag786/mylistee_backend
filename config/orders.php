<?php

return [

    /*
    |--------------------------------------------------------------------------
    | "Most ordered" social proof
    |--------------------------------------------------------------------------
    |
    | Powers the "🔥 N ordered" / Popular badge on the customer menu. A product
    | or combo is Popular when it has been ordered at least `threshold` times
    | (quantity, across non-cancelled orders) within the last `window_days`.
    |
    */

    'popular' => [
        'window_days' => (int) env('ORDERS_POPULAR_WINDOW_DAYS', 90),
        'threshold' => (int) env('ORDERS_POPULAR_THRESHOLD', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Completing many orders together
    |--------------------------------------------------------------------------
    |
    | How many orders a shop can mark paid and done in one tap.
    |
    */

    'complete_many' => [
        'max' => (int) env('ORDERS_COMPLETE_MANY_MAX', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | A second order from the same customer
    |--------------------------------------------------------------------------
    |
    | Within this many minutes it joins the first bill, when that bill is not
    | paid and the order not complete. The shop picks one of the choices, or off.
    |
    */

    'repeat' => [
        'minutes' => (int) env('ORDERS_REPEAT_MINUTES', 120),
        'choices' => [60, 120, 180, 240],
    ],

    /*
    |--------------------------------------------------------------------------
    | Payments to the shop's own UPI
    |--------------------------------------------------------------------------
    |
    | How many payments the shop's "check your bank" list holds at once, and
    | after how many checks in a day it is told about Listee Pay.
    |
    */

    'upi' => [
        'list' => (int) env('ORDERS_UPI_LIST', 100),
        'nudge_from' => (int) env('ORDERS_UPI_NUDGE_FROM', 3),
    ],

];
