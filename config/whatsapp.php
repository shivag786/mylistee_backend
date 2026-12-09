<?php

/*
 * WhatsApp straight through Meta's Cloud API (no middleman). The admin panel
 * (admin → WhatsApp) is where these are normally saved; the .env values below
 * are only a fallback for a value the panel leaves empty.
 */
return [
    'api_version' => env('WHATSAPP_API_VERSION', 'v25.0'),
    'graph_url' => 'https://graph.facebook.com',

    'token' => env('WHATSAPP_TOKEN'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'waba_id' => env('WHATSAPP_WABA_ID'),
    'app_id' => env('WHATSAPP_APP_ID'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    /*
     * What Meta charges per delivered message in India, before GST (₹). Only
     * the starting values for the admin's wallet estimate: the admin edits
     * them, and each message's real cost is taken from Meta's webhook.
     */
    'rates' => [
        'marketing' => 1.09,
        'utility' => 0.145,
        'authentication' => 0.145,
    ],
    'gst_percent' => 18,
];
