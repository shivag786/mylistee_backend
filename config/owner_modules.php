<?php

/**
 * Toggleable business-owner menu modules. An admin turns these on/off globally
 * (Owner menu page → `owner_<id>` feature flags). When off, the module is hidden
 * from every owner's navigation and its route is blocked.
 *
 * Core modules (Dashboard, Business profile, Plan & billing) are intentionally
 * NOT listed here — they can never be disabled, so an owner is never locked out
 * of their own account or billing.
 *
 * The frontend owner nav references the same ids (see frontend ownerNav.ts).
 */
return [
    'orders' => ['name' => 'Orders', 'description' => 'Incoming order queue + status actions'],
    'products' => ['name' => 'Products / Menu', 'description' => 'Manage products and the menu'],
    'tables' => ['name' => 'Tables & service', 'description' => 'Dine-in tables, pickup and delivery settings'],
    'combos' => ['name' => 'Combos', 'description' => 'Combo builder'],
    'grow_sales' => ['name' => 'Grow sales', 'description' => 'Promotions and discounts'],
    'rewards' => ['name' => 'Rewards & coupons', 'description' => 'Bill discount, come-back and loyalty-step coupons, coupon codes — for shops and customers'],
    'loyalty' => ['name' => 'Loyalty coins', 'description' => 'Listee coins customers earn and spend — for shops and customers'],
    'redeem' => ['name' => 'Redeem', 'description' => 'Redeem reward PINs at the counter'],
    'spin_rewards' => ['name' => 'Spin rewards', 'description' => 'Spinner offers'],
    'analytics' => ['name' => 'Analytics', 'description' => 'Business insights and stats'],
    'reels' => ['name' => 'Reels', 'description' => 'Short videos and photo reels shown on the customer home page'],
    'customers' => ['name' => 'Customers', 'description' => 'The shop\'s own customer list, kept by mobile number'],
    'reviews' => ['name' => 'Reviews', 'description' => 'Customer reviews, replies and the shareable review link'],
    'qr' => ['name' => 'QR code', 'description' => 'Business QR code'],
    'notifications' => ['name' => 'Notify customers', 'description' => 'Push notifications to followers and customers (monthly reach set per plan)'],
    'whatsapp' => ['name' => 'WhatsApp offers', 'description' => 'Ready-made WhatsApp offer templates sent to customers (monthly messages set per plan)'],
    'billing' => ['name' => 'GST billing & day close', 'description' => 'GST bills, invoice numbers, day-end report and cash count'],
    'staff' => ['name' => 'Staff & roles', 'description' => 'Staff logins with permissions, and alerts on what they do'],
    'custom_cakes' => ['name' => 'Custom cakes', 'description' => 'Customers design a cake; the shop sets rates, designs and makes it (also switch it per category in Categories)'],
    'attendance' => ['name' => 'Staff attendance', 'description' => 'Selfie + GPS or shop-tablet check in/out, late alerts, monthly summary'],
];
