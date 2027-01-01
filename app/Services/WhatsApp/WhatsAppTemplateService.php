<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp templates: made here and submitted to Meta for approval, or synced
 * from the WhatsApp account (templates made in Meta's WhatsApp Manager too).
 *
 * Each {{n}} in a template is filled from a "source" the admin picks: the
 * customer's name, the shop's name, an order number, the OTP… or `custom`,
 * which a shop owner types in when sending (their offer, discount, date), or
 * `fixed`, a value the admin sets once.
 */
class WhatsAppTemplateService
{
    /** Where a variable's value comes from. `for` = which messages can supply it. */
    public const SOURCES = [
        'customer_name' => ['label' => "Customer's name", 'for' => 'all', 'sample' => 'Priya'],
        'shop_name' => ['label' => 'Shop name', 'for' => 'all', 'sample' => 'Sharma Sweets'],
        'shop_link' => ['label' => 'Shop link', 'for' => 'all', 'sample' => 'https://listee.org/b/sharma-sweets'],
        'shop_slug' => ['label' => 'Shop link ending (for a URL button)', 'for' => 'all', 'sample' => 'sharma-sweets'],
        'shop_phone' => ['label' => 'Shop phone', 'for' => 'all', 'sample' => '9876543210'],
        'order_token' => ['label' => 'Order number', 'for' => 'order', 'sample' => 'A12'],
        'order_total' => ['label' => 'Order total', 'for' => 'order', 'sample' => '₹340'],
        'order_amount' => ['label' => 'Amount, number only (after "Rs.")', 'for' => 'order', 'sample' => '340'],
        'order_items' => ['label' => 'Items count', 'for' => 'order', 'sample' => '3 items'],
        'order_item_list' => ['label' => 'Items with quantity (one line)', 'for' => 'order', 'sample' => '2 x Masala Chai, 1 x Samosa'],
        'bill_total' => ['label' => 'Bill total', 'for' => 'order', 'sample' => '₹120'],
        'amount_due' => ['label' => 'Amount left to pay', 'for' => 'order', 'sample' => '₹120'],
        'order_service' => ['label' => 'Order type', 'for' => 'order', 'sample' => 'Home delivery'],
        'order_pay_id' => ['label' => 'Bill link ending (for a Pay button)', 'for' => 'order', 'sample' => '9b2f3c1e-5d4a-4f7e-9c11-2a6b8d0e4f53'],
        'otp_code' => ['label' => 'One-time code', 'for' => 'otp', 'sample' => '482913'],
        'status_line' => ['label' => 'What happened (one line)', 'for' => 'order', 'sample' => 'the shop has set the price. Pay the ₹500 advance to book your cake.'],
        'order_details' => ['label' => 'Order details (one line)', 'for' => 'order', 'sample' => 'Chocolate truffle cake, 1 kg, eggless'],
        'order_when' => ['label' => 'Date and time', 'for' => 'order', 'sample' => 'Sat 20 Dec, 5–7 PM, pickup'],
        'shop_order_link' => ['label' => "Order link ending for the shop's View order button", 'for' => 'order', 'sample' => 'cake-9b2f3c1e-5d4a-4f7e-9c11-2a6b8d0e4f53'],
        'customer_order_link' => ['label' => "Order link ending for the customer's View details button", 'for' => 'order', 'sample' => '9b2f3c1e-5d4a-4f7e-9c11-2a6b8d0e4f53'],
        'next_offer' => ['label' => 'Next-visit offer', 'for' => 'order', 'sample' => '10% off up to ₹50'],
        'next_code' => ['label' => 'Next-visit code', 'for' => 'order', 'sample' => 'NEXTAB12C'],
        'next_valid_till' => ['label' => 'Next-visit code valid till', 'for' => 'order', 'sample' => '31 Dec 2026'],
        'game_prize' => ['label' => 'Prize won in a game', 'for' => 'game', 'sample' => 'Cold coffee for ₹59'],
        'game_valid_till' => ['label' => 'Game prize valid till', 'for' => 'game', 'sample' => '27 Dec, 6:00 PM'],
        'shop_play' => ['label' => 'Shop link ending that opens the games (for a Play button)', 'for' => 'game', 'sample' => 'sharma-sweets?play=1'],
        'custom' => ['label' => 'Shop owner types it', 'for' => 'shop', 'sample' => ''],
        'fixed' => ['label' => 'Fixed text (set here)', 'for' => 'all', 'sample' => ''],
        'shop_image' => ['label' => "Shop's cover photo", 'for' => 'image', 'sample' => ''],
        'template_image' => ['label' => 'Image used at approval', 'for' => 'image', 'sample' => ''],
        'bill_pdf' => ['label' => 'The bill as a PDF', 'for' => 'document', 'sample' => ''],
    ];

    /**
     * Ready-made templates the admin can submit in one go. Marketing ones are
     * for shops (owner fills the offer); utility ones are Listee's own order
     * messages. Placeholders are numbered as WhatsApp wants: {{1}}, {{2}}…
     */
    public const PRESETS = [
        // Greetings from Listee itself (admin → WhatsApp → Greetings): customers
        // with a name, customers without one, and shops (the blank is the shop's name).
        [
            'key' => 'new_year_customer',
            'title' => 'New Year: customers, with name',
            'name' => 'listee_new_year_customer',
            'category' => 'MARKETING',
            'forShops' => false,
            'greeting' => 'customers',
            'header' => null,
            'body' => "Happy New Year, {{1}}! 🎉\n\nThank you for being with Listee. We wish you and your family good health, happiness and success this year.\n\nWith love,\nTeam Listee",
            'bodyVars' => [['source' => 'customer_name']],
            'footer' => 'Reply STOP to stop messages',
            'buttons' => [['type' => 'URL', 'text' => 'Open Listee', 'url' => 'https://listee.org']],
        ],
        [
            'key' => 'new_year_customer_plain',
            'title' => 'New Year: customers, without name',
            'name' => 'listee_new_year_customer_plain',
            'category' => 'MARKETING',
            'forShops' => false,
            'greeting' => 'customersPlain',
            'header' => null,
            'body' => "Happy New Year! 🎉\n\nThank you for being with Listee. We wish you and your family good health, happiness and success this year.\n\nWith love,\nTeam Listee",
            'bodyVars' => [],
            'footer' => 'Reply STOP to stop messages',
            'buttons' => [['type' => 'URL', 'text' => 'Open Listee', 'url' => 'https://listee.org']],
        ],
        [
            'key' => 'new_year_shop',
            'title' => 'New Year: shops',
            'name' => 'listee_new_year_shop',
            'category' => 'MARKETING',
            'forShops' => false,
            'greeting' => 'shops',
            'header' => null,
            'body' => "Happy New Year to everyone at {{1}}! 🎉\n\nThank you for growing your shop with Listee. We wish you more customers, more orders and a great year of business.\n\nWith love,\nTeam Listee",
            'bodyVars' => [['source' => 'customer_name', 'sample' => 'Sharma Sweets']],
            'footer' => 'Reply STOP to stop messages',
            'buttons' => [['type' => 'URL', 'text' => 'Open my shop', 'url' => 'https://listee.org/business/dashboard']],
        ],
        [
            'key' => 'shop_offer',
            'title' => 'Shop offer',
            'name' => 'listee_shop_offer',
            'category' => 'MARKETING',
            'forShops' => true,
            // Meta allows no emoji in a heading.
            'header' => ['format' => 'TEXT', 'text' => 'Special offer at {{1}}', 'var' => ['source' => 'shop_name']],
            'body' => "Hi {{1}},\n\n{{2}} has a special offer for you:\n*{{3}}*\n\nValid till {{4}}. Visit us or order on Listee.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'custom', 'label' => 'Offer', 'sample' => 'Flat 20% off on all sweets'],
                ['source' => 'custom', 'label' => 'Valid till', 'sample' => '31 Oct'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'See the offer', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
        ],
        [
            'key' => 'shop_discount',
            'title' => 'Discount code',
            'name' => 'listee_shop_discount',
            'category' => 'MARKETING',
            'forShops' => true,
            'header' => null,
            'body' => "Hi {{1}} 👋\n\nGet *{{2}}* at {{3}}.\nUse code *{{4}}* on your next order.\n\nHurry, offer ends soon!",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'custom', 'label' => 'Discount', 'sample' => '15% off'],
                ['source' => 'shop_name'],
                ['source' => 'custom', 'label' => 'Code', 'sample' => 'DIWALI15'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Order now', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
        ],
        [
            'key' => 'shop_new_arrival',
            'title' => 'New arrival',
            'name' => 'listee_new_arrival',
            'category' => 'MARKETING',
            'forShops' => true,
            'header' => null,
            // Meta rejects a message that ends on a blank, so it closes with text.
            'body' => "Hi {{1}},\n\nSomething new just arrived at {{2}}: *{{3}}* ✨\n{{4}}\n\nCome and try it, or order on Listee.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'custom', 'label' => 'What is new', 'sample' => 'Kaju Katli with saffron'],
                ['source' => 'custom', 'label' => 'One line about it', 'sample' => 'Fresh today, limited pieces.'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Have a look', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
        ],
        [
            'key' => 'shop_new_combo',
            'title' => 'New combo',
            'name' => 'listee_new_combo',
            'category' => 'MARKETING',
            'forShops' => true,
            'header' => null,
            'body' => "Hi {{1}},\n\nNew combo at {{2}} 🍱\n*{{3}}* for just *{{4}}*.\n\nOrder now on Listee.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'custom', 'label' => 'Combo', 'sample' => 'Burger + Fries + Cold drink'],
                ['source' => 'custom', 'label' => 'Price', 'sample' => '₹149'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Order now', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
        ],
        [
            'key' => 'shop_festival',
            'title' => 'Festival greeting',
            'name' => 'listee_festival_offer',
            'category' => 'MARKETING',
            'forShops' => true,
            'header' => null,
            'body' => "Happy {{1}}, {{2}}! 🪔\n\nCelebrate with {{3}} — {{4}}.\n\nWishing you and your family joy.",
            'bodyVars' => [
                ['source' => 'custom', 'label' => 'Festival', 'sample' => 'Diwali'],
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'custom', 'label' => 'Festival offer', 'sample' => 'gift boxes from ₹299'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Visit shop', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
        ],
        [
            'key' => 'shop_miss_you',
            'title' => 'We miss you',
            'name' => 'listee_we_miss_you',
            'category' => 'MARKETING',
            'forShops' => true,
            'header' => null,
            'body' => "Hi {{1}}, we miss you at {{2}}! 💛\n\nCome back and enjoy *{{3}}* on your next visit.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'custom', 'label' => 'Welcome-back offer', 'sample' => 'a free dessert'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Order again', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
        ],
        [
            'key' => 'login_code',
            'title' => 'Login code (forgot PIN)',
            'name' => 'listee_login_code',
            'category' => 'AUTHENTICATION',
            'forShops' => false,
            'event' => 'otp',
            'header' => null,
            // Meta writes an authentication template's words itself.
            'body' => self::OTP_BODY,
            'bodyVars' => [['source' => 'otp_code']],
            'footer' => 'This code expires in 10 minutes.',
            'buttons' => [['type' => 'OTP', 'text' => 'Copy code']],
        ],
        [
            'key' => 'order_new_owner',
            'title' => 'New order (to shop)',
            'name' => 'listee_new_order_shop',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_placed_owner',
            'header' => null,
            'body' => "🛎️ New order *{{1}}* at {{2}}\n\n{{3}} · {{4}} · {{5}}\nCustomer: {{6}}\n\nOpen Listee Business to accept it.",
            'bodyVars' => [
                ['source' => 'order_token'],
                ['source' => 'shop_name'],
                ['source' => 'order_service'],
                ['source' => 'order_total'],
                ['source' => 'order_items'],
                ['source' => 'customer_name'],
            ],
            'footer' => null,
            'buttons' => [],
        ],
        [
            'key' => 'order_placed',
            'title' => 'Order placed (to customer)',
            'name' => 'listee_order_placed',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_placed',
            'header' => null,
            'body' => "Hi {{1}}, your order *{{2}}* at {{3}} is placed ✅\n\nTotal: {{4}}. We will tell you when the shop accepts it.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'order_token'],
                ['source' => 'shop_name'],
                ['source' => 'order_total'],
            ],
            'footer' => null,
            'buttons' => [],
        ],
        [
            'key' => 'order_accepted',
            'title' => 'Order accepted',
            'name' => 'listee_order_accepted',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_accepted',
            'header' => null,
            'body' => 'Hi {{1}}, {{2}} accepted your order *{{3}}* and is preparing it 👨‍🍳',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'order_token'],
            ],
            'footer' => null,
            'buttons' => [],
        ],
        [
            'key' => 'order_ready',
            'title' => 'Order ready',
            'name' => 'listee_order_ready',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_ready',
            'header' => null,
            'body' => "Hi {{1}}, your order *{{2}}* at {{3}} is ready 🍽️\n\n{{4}}",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'order_token'],
                ['source' => 'shop_name'],
                ['source' => 'fixed', 'value' => 'Please collect it at the counter, or it is on its way if you chose delivery.', 'sample' => 'Please collect it at the counter.'],
            ],
            'footer' => null,
            'buttons' => [],
        ],
        [
            'key' => 'order_completed',
            'title' => 'Order completed',
            'name' => 'listee_order_completed',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_completed',
            'header' => null,
            'body' => 'Thank you {{1}}! Your order *{{2}}* at {{3}} is complete ✅',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'order_token'],
                ['source' => 'shop_name'],
            ],
            'footer' => null,
            'buttons' => [],
        ],
        [
            'key' => 'order_cancelled',
            'title' => 'Order cancelled',
            'name' => 'listee_order_cancelled',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_cancelled',
            'header' => null,
            'body' => 'Hi {{1}}, your order *{{2}}* at {{3}} was cancelled. Any online payment is refunded to you.',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'order_token'],
                ['source' => 'shop_name'],
            ],
            'footer' => null,
            'buttons' => [],
        ],
        [
            'key' => 'order_payment',
            'title' => 'Payment request (to customer)',
            'name' => 'listee_bill_pay_now',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_payment',
            'header' => null,
            'body' => 'Hi {{1}}, thank you for your order at {{2}}.

Bill no.: {{3}}
Items: {{4}}
Total: {{5}}
To pay: *{{6}}*

Tap Pay now to pay by UPI. Please ignore this if you have already paid.',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'order_token'],
                ['source' => 'order_item_list'],
                ['source' => 'bill_total'],
                ['source' => 'amount_due'],
            ],
            'footer' => 'Sent by Listee for the shop',
            'buttons' => [['type' => 'URL', 'text' => 'Pay now', 'url' => 'https://listee.org/pay/{{1}}', 'var' => ['source' => 'order_pay_id']]],
        ],
        [
            'key' => 'order_receipt',
            'title' => 'Paid bill (to customer)',
            'name' => 'listee_bill_receipt',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_receipt',
            'header' => null,
            'body' => 'Hi {{1}}, thank you for your order at {{2}}.

Your bill *{{3}}* of {{4}} is paid. Tap the button below to see your bill.',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'order_token'],
                ['source' => 'order_total'],
            ],
            'footer' => 'Sent by Listee for the shop',
            'buttons' => [['type' => 'URL', 'text' => 'View bill', 'url' => 'https://listee.org/pay/{{1}}', 'var' => ['source' => 'order_pay_id']]],
        ],
        [
            'key' => 'next_visit',
            'title' => 'Paid bill + next-visit offer (to customer, shop pays)',
            'name' => 'listee_bill_next_visit',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'next_visit_offer',
            'header' => null,
            'body' => 'Hi {{1}}, thank you for visiting {{2}}.

Your bill *{{3}}* of {{4}} is paid.

Your reward for the next visit: *{{5}}*
Code: *{{6}}*, valid till {{7}}.

Show this code at the counter on your next visit.',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'shop_name'],
                ['source' => 'order_token'],
                ['source' => 'order_total'],
                ['source' => 'next_offer'],
                ['source' => 'next_code'],
                ['source' => 'next_valid_till'],
            ],
            'footer' => 'Sent by Listee for the shop',
            'buttons' => [['type' => 'URL', 'text' => 'View bill', 'url' => 'https://listee.org/pay/{{1}}', 'var' => ['source' => 'order_pay_id']]],
        ],
        [
            'key' => 'game_won',
            'title' => 'Game won, play again (to customer, shop pays)',
            'name' => 'listee_game_won',
            'category' => 'MARKETING',
            'forShops' => false,
            'event' => 'game_won',
            'header' => null,
            'body' => "Hi {{1}}, you won *{{2}}* at {{3}}! 🎉\n\nIt is in your Listee wallet, valid till {{4}}. Show the PIN at the counter.\n\nWant to win more? Tap below and play again.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'game_prize'],
                ['source' => 'shop_name'],
                ['source' => 'game_valid_till'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Play again', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_play']]],
        ],
        [
            'key' => 'shop_order_alert',
            'title' => 'Order alert (to shop, shop pays)',
            'name' => 'listee_shop_order_alert',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'shop_order_alert',
            'header' => null,
            'body' => 'Hello {{1}}, {{2}}

Order: *{{3}}*
Customer: {{4}}
Details: {{5}}
Date and time: {{6}}
Amount: {{7}}

Tap View order to see the full order in Listee Business.',
            'bodyVars' => [
                ['source' => 'shop_name'],
                ['source' => 'status_line'],
                ['source' => 'order_token'],
                ['source' => 'customer_name'],
                ['source' => 'order_details'],
                ['source' => 'order_when'],
                ['source' => 'order_total'],
            ],
            'footer' => 'Listee Business',
            'buttons' => [['type' => 'URL', 'text' => 'View order', 'url' => 'https://listee.org/biz/{{1}}', 'var' => ['source' => 'shop_order_link']]],
        ],
        [
            'key' => 'order_update_customer',
            'title' => 'Cake order update (to customer, shop pays)',
            'name' => 'listee_order_status_update',
            'category' => 'UTILITY',
            'forShops' => false,
            'event' => 'order_update_customer',
            'header' => null,
            'body' => 'Hi {{1}}, {{2}}

Shop: {{3}}
Order: *{{4}}*
Details: {{5}}
Date and time: {{6}}
Amount: {{7}}

Tap View details to see your full order. For any help, call the shop on {{8}}.',
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'status_line'],
                ['source' => 'shop_name'],
                ['source' => 'order_token'],
                ['source' => 'order_details'],
                ['source' => 'order_when'],
                ['source' => 'order_total'],
                ['source' => 'shop_phone'],
            ],
            'footer' => 'Sent by Listee for the shop',
            'buttons' => [['type' => 'URL', 'text' => 'View details', 'url' => 'https://listee.org/cake-orders/{{1}}', 'var' => ['source' => 'customer_order_link']]],
        ],
    ];

    public function __construct(private readonly MetaCloudClient $client) {}

    /** Meta's own wording for a login-code template (it writes the text itself). */
    public const OTP_BODY = '{{1}} is your verification code. For your security, do not share this code.';

    /**
     * Submit a template to Meta for approval and keep it here.
     *
     * @param  array<string, mixed>  $data  validated admin input (see WhatsAppController::storeTemplate)
     */
    public function create(array $data, ?UploadedFile $image = null): WhatsAppTemplate
    {
        $name = Str::of((string) $data['name'])->lower()->replaceMatches('/[^a-z0-9_]+/', '_')->trim('_')->limit(100, '')->value();
        $language = (string) ($data['language'] ?? 'en');
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Give the template a name (letters, numbers, underscores).']]);
        }
        if (WhatsAppTemplate::query()->where('name', $name)->where('language', $language)->exists()) {
            throw ValidationException::withMessages(['name' => ["A template called {$name} already exists. Pick another name."]]);
        }

        $category = strtoupper((string) $data['category']);
        if ($category === 'AUTHENTICATION') {
            return $this->createOtp($name, $language, $data);
        }

        $headerFormat = $data['headerFormat'] ?? null;
        $body = trim(str_replace(["\r\n", "\r"], "\n", (string) $data['body']));
        $bodyVars = array_values((array) ($data['bodyVars'] ?? []));
        $buttons = array_values((array) ($data['buttons'] ?? []));

        $this->checkPlaceholders($body, count($bodyVars), 'body');
        if ($headerFormat === 'TEXT') {
            $this->checkPlaceholders((string) ($data['header'] ?? ''), WhatsAppTemplate::countVars($data['header'] ?? '') > 0 ? 1 : 0, 'header');
        }

        $samples = array_map(fn ($v) => $this->sample($v), $bodyVars);
        $components = [];

        $headerVar = null;
        $mediaUrl = null;
        if ($headerFormat === 'TEXT') {
            $header = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => (string) $data['header']];
            if (WhatsAppTemplate::countVars($data['header']) > 0) {
                $headerVar = (array) ($data['headerVar'] ?? ['source' => 'custom', 'label' => 'Header']);
                $header['example'] = ['header_text' => [$this->sample($headerVar)]];
            }
            $components[] = $header;
        } elseif ($headerFormat === 'IMAGE') {
            if ($image === null) {
                throw ValidationException::withMessages(['image' => ['Add the header image.']]);
            }
            $components[] = ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => [$this->client->uploadMedia($image)]]];
            // Meta's copy is only for review; each send points at Listee's own copy.
            $path = $image->store('whatsapp', 'public');
            $mediaUrl = Storage::disk('public')->url($path);
            $headerVar = ['source' => (string) ($data['headerVar']['source'] ?? 'template_image')];
        }

        $bodyComponent = ['type' => 'BODY', 'text' => $body];
        if ($samples !== []) {
            $bodyComponent['example'] = ['body_text' => [$samples]];
        }
        $components[] = $bodyComponent;

        if (filled($data['footer'] ?? null)) {
            $components[] = ['type' => 'FOOTER', 'text' => (string) $data['footer']];
        }

        $buttonVars = [];
        if ($buttons !== []) {
            $metaButtons = [];
            foreach ($buttons as $i => $b) {
                $button = ['type' => $b['type'], 'text' => $b['text']];
                if ($b['type'] === 'URL') {
                    $button['url'] = $b['url'];
                    if (WhatsAppTemplate::countVars($b['url'] ?? '') > 0) {
                        $buttonVars[(string) $i] = (array) ($b['var'] ?? ['source' => 'shop_slug']);
                        // Meta reviews a link that changes with one full example.
                        $button['example'] = [str_replace('{{1}}', $this->sample($buttonVars[(string) $i]), (string) $b['url'])];
                    }
                } elseif ($b['type'] === 'PHONE_NUMBER') {
                    $button['phone_number'] = $b['phone_number'];
                }
                $metaButtons[] = $button;
            }
            $components[] = ['type' => 'BUTTONS', 'buttons' => $metaButtons];
        }

        $created = $this->client->createTemplate([
            'name' => $name,
            'language' => $language,
            'category' => $category === 'MARKETING' ? 'MARKETING' : 'UTILITY',
            'components' => $components,
        ]);

        return WhatsAppTemplate::create([
            'name' => $name,
            'display_name' => (string) ($data['displayName'] ?? $name),
            'language' => $language,
            'category' => strtoupper((string) ($created['category'] ?? $category)),
            'header_format' => $headerFormat,
            'header' => $headerFormat === 'TEXT' ? (string) $data['header'] : null,
            'header_media_url' => $mediaUrl,
            'body' => $body,
            'footer' => $data['footer'] ?? null,
            'buttons' => array_map(fn ($b) => Arr::except($b, ['var']), $buttons),
            'samples' => $samples,
            'variables' => [
                'header' => $headerVar,
                'body' => array_map(fn ($v) => $this->cleanVar($v), $bodyVars),
                'buttons' => (object) array_map(fn ($v) => $this->cleanVar($v), $buttonVars),
            ],
            'for_shops' => $category === 'MARKETING' && ! empty($data['forShops']),
            'status' => strtoupper((string) ($created['status'] ?? 'PENDING')),
            'wa_template_id' => isset($created['id']) ? (string) $created['id'] : null,
            'source' => 'listee',
            'synced_at' => now(),
        ]);
    }

    /**
     * A login-code (Authentication) template: Meta writes the words itself,
     * with a "Copy code" button and a 10-minute expiry note.
     *
     * @param  array<string, mixed>  $data
     */
    private function createOtp(string $name, string $language, array $data): WhatsAppTemplate
    {
        $created = $this->client->createTemplate([
            'name' => $name,
            'language' => $language,
            'category' => 'AUTHENTICATION',
            'components' => [
                ['type' => 'BODY', 'add_security_recommendation' => true],
                ['type' => 'FOOTER', 'code_expiration_minutes' => 10],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy code']]],
            ],
        ]);

        return WhatsAppTemplate::create([
            'name' => $name,
            'display_name' => (string) ($data['displayName'] ?? 'Login code'),
            'language' => $language,
            'category' => 'AUTHENTICATION',
            'body' => self::OTP_BODY,
            'footer' => 'This code expires in 10 minutes.',
            'buttons' => [['type' => 'OTP', 'text' => 'Copy code']],
            'samples' => ['482913'],
            'variables' => ['header' => null, 'body' => [['source' => 'otp_code']], 'buttons' => (object) ['0' => ['source' => 'otp_code']]],
            'for_shops' => false,
            'status' => strtoupper((string) ($created['status'] ?? 'PENDING')),
            'wa_template_id' => isset($created['id']) ? (string) $created['id'] : null,
            'source' => 'listee',
            'synced_at' => now(),
        ]);
    }

    /**
     * Pull every template from the WhatsApp account: new ones appear here
     * (ones made in Meta's WhatsApp Manager too), and approval status /
     * content stay current. How variables are filled is kept unless the
     * template's placeholders changed.
     *
     * @return array{added: int, updated: int}
     */
    public function sync(): array
    {
        $added = 0;
        $updated = 0;

        foreach ($this->client->templates() as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $language = (string) ($row['language'] ?? 'en');
            $metaId = isset($row['id']) ? (string) $row['id'] : null;
            $template = WhatsAppTemplate::query()
                ->where(fn ($q) => $q->where('name', $name)->where('language', $language))
                ->when($metaId !== null, fn ($q) => $q->orWhere('wa_template_id', $metaId))
                ->first();

            $parts = collect((array) ($row['components'] ?? []))->keyBy(fn ($c) => strtoupper((string) ($c['type'] ?? '')));
            $header = (array) ($parts['HEADER'] ?? []);
            $headerFormat = filled($header['format'] ?? null) ? strtoupper((string) $header['format']) : null;
            $category = strtoupper((string) ($row['category'] ?? 'UTILITY'));
            $body = (string) ($parts['BODY']['text'] ?? ($category === 'AUTHENTICATION' ? self::OTP_BODY : ''));
            $buttons = array_values(array_filter((array) ($parts['BUTTONS']['buttons'] ?? []), 'is_array'));
            $exampleImage = $header['example']['header_handle'][0] ?? null;

            $fields = [
                'name' => $name,
                'language' => $language,
                'category' => $category,
                'header_format' => $headerFormat,
                'header' => $headerFormat === 'TEXT' ? ($header['text'] ?? null) : null,
                'header_media_url' => $template?->header_media_url ?: (is_string($exampleImage) && str_starts_with($exampleImage, 'https://') ? $exampleImage : null),
                'body' => $body,
                'footer' => $parts['FOOTER']['text'] ?? null,
                'buttons' => $buttons,
                'status' => strtoupper((string) ($row['status'] ?? 'PENDING')),
                'rejection_reason' => filled($row['rejected_reason'] ?? null) && strtoupper((string) $row['rejected_reason']) !== 'NONE' ? mb_substr((string) $row['rejected_reason'], 0, 500) : null,
                'wa_template_id' => $metaId ?? $template?->wa_template_id,
                'synced_at' => now(),
            ];

            if ($template === null) {
                $fields['display_name'] = $name;
                $fields['source'] = 'meta';
                $fields['variables'] = $this->defaultVariables($fields);
                WhatsAppTemplate::create($fields);
                $added++;

                continue;
            }

            $template->fill($fields);
            if (! $this->variablesFit($template)) {
                $template->variables = $this->defaultVariables($fields);
            }
            $template->save();
            $updated++;
        }

        return compact('added', 'updated');
    }

    /**
     * Admin changes how a template is used: who may send it and how each
     * variable is filled. The text itself can't change once submitted — Meta
     * approved those exact words.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateUsage(WhatsAppTemplate $template, array $data): WhatsAppTemplate
    {
        if (array_key_exists('displayName', $data) && filled($data['displayName'])) {
            $template->display_name = (string) $data['displayName'];
        }
        if (array_key_exists('forShops', $data)) {
            $template->for_shops = (bool) $data['forShops'] && $template->category === 'MARKETING';
        }
        if (array_key_exists('variables', $data)) {
            $vars = (array) $data['variables'];
            $next = [
                'header' => isset($vars['header']) && is_array($vars['header']) ? $this->cleanVar($vars['header']) : null,
                'body' => array_map(fn ($v) => $this->cleanVar((array) $v), array_values((array) ($vars['body'] ?? []))),
                'buttons' => (object) array_map(fn ($v) => $this->cleanVar((array) $v), (array) ($vars['buttons'] ?? [])),
            ];
            if (count($next['body']) !== WhatsAppTemplate::countVars($template->body)) {
                throw ValidationException::withMessages(['variables' => ['Set a value for each {{n}} in the message.']]);
            }
            $template->variables = $next;
        }
        $template->save();

        return $template;
    }

    /**
     * The variables a shop owner types when sending this template.
     *
     * @return list<array{key: string, label: string, sample: string}>
     */
    public function ownerFields(WhatsAppTemplate $template): array
    {
        $fields = [];
        $vars = (array) $template->variables;
        if (($vars['header']['source'] ?? null) === 'custom') {
            $fields[] = ['key' => 'header', 'label' => (string) ($vars['header']['label'] ?? 'Heading'), 'sample' => (string) ($vars['header']['sample'] ?? '')];
        }
        foreach (array_values((array) ($vars['body'] ?? [])) as $i => $var) {
            if (($var['source'] ?? null) === 'custom') {
                $fields[] = ['key' => "body.{$i}", 'label' => (string) ($var['label'] ?? 'Value '.($i + 1)), 'sample' => (string) ($var['sample'] ?? '')];
            }
        }
        foreach ((array) ($vars['buttons'] ?? []) as $index => $var) {
            if (($var['source'] ?? null) === 'custom') {
                $fields[] = ['key' => "button.{$index}", 'label' => (string) ($var['label'] ?? 'Link'), 'sample' => (string) ($var['sample'] ?? '')];
            }
        }

        return $fields;
    }

    /**
     * Fill the template's variables: the values the send call takes.
     *
     * @param  array<string, string|null>  $context  source => value (customer_name, order_token…)
     * @param  array<string, string>  $typed  owner-typed values keyed "header" / "body.0" / "button.1"
     * @return array{header: list<string>, body: list<string>, buttons: array<string, list<string>>}
     */
    public function resolve(WhatsAppTemplate $template, array $context, array $typed = []): array
    {
        $vars = (array) $template->variables;
        $pick = function (?array $var, string $key) use ($context, $typed, $template): string {
            $source = $var['source'] ?? 'fixed';
            $value = match ($source) {
                'custom' => $typed[$key] ?? null,
                'fixed' => $var['value'] ?? null,
                'template_image' => $template->header_media_url,
                default => $context[$source] ?? null,
            };
            $value = trim((string) $value);

            // WhatsApp refuses an empty parameter; never let one through.
            return $value !== '' ? Str::limit($value, 900, '…') : ($source === 'customer_name' ? 'there' : '-');
        };

        $header = [];
        if ($template->header_format === 'TEXT' && WhatsAppTemplate::countVars($template->header) > 0) {
            $header[] = $pick($vars['header'] ?? null, 'header');
        } elseif (in_array($template->header_format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $source = $vars['header']['source'] ?? 'template_image';
            $url = in_array($source, ['shop_image', 'bill_pdf'], true) ? ($context[$source] ?? null) : null;
            $header[] = $url ?: (string) $template->header_media_url;
        }

        $body = [];
        foreach (array_values((array) ($vars['body'] ?? [])) as $i => $var) {
            $body[] = $pick((array) $var, "body.{$i}");
        }

        $buttons = [];
        foreach ((array) ($vars['buttons'] ?? []) as $index => $var) {
            $buttons[(string) $index] = [$pick((array) $var, "button.{$index}")];
        }

        return ['header' => $header, 'body' => $body, 'buttons' => $buttons];
    }

    /** @return array<string, mixed> */
    public function present(WhatsAppTemplate $template): array
    {
        return [
            'id' => $template->uuid,
            'name' => $template->name,
            'displayName' => $template->display_name ?: $template->name,
            'language' => $template->language,
            'category' => $template->category,
            'headerFormat' => $template->header_format,
            'header' => $template->header,
            'headerMediaUrl' => $template->header_media_url,
            'body' => $template->body,
            'footer' => $template->footer,
            'buttons' => $template->buttons ?? [],
            'variables' => [
                'header' => $template->variables['header'] ?? null,
                'body' => array_values((array) ($template->variables['body'] ?? [])),
                'buttons' => (object) ($template->variables['buttons'] ?? []),
            ],
            'forShops' => $template->for_shops,
            'status' => $template->status,
            'rejectionReason' => $template->rejection_reason,
            'source' => $template->source,
            'syncedAt' => $template->synced_at?->toIso8601String(),
            'createdAt' => $template->created_at?->toIso8601String(),
        ];
    }

    /** The placeholders must run {{1}}..{{n}} with a value for each. */
    private function checkPlaceholders(string $text, int $given, string $field): void
    {
        $count = WhatsAppTemplate::countVars($text);
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $text, $m);
        $numbers = array_map('intval', array_unique($m[1]));
        sort($numbers);
        if ($numbers !== [] && $numbers !== range(1, $count)) {
            throw ValidationException::withMessages([$field => ['Number the blanks in order: {{1}}, {{2}}, {{3}}…']]);
        }
        if ($count !== $given) {
            throw ValidationException::withMessages([$field => ["The {$field} has {$count} blanks; set how each one is filled."]]);
        }
        if ($field === 'body' && preg_match('/^\s*\{\{|\}\}\s*$/', $text)) {
            throw ValidationException::withMessages([$field => ['WhatsApp does not allow the message to start or end with a {{blank}}. Add a word or full stop.']]);
        }
    }

    /** A sample value Meta can read while reviewing the template. */
    private function sample(array $var): string
    {
        $source = (string) ($var['source'] ?? 'custom');
        $sample = trim((string) ($var['sample'] ?? $var['value'] ?? ''));

        return $sample !== '' ? $sample : ((self::SOURCES[$source]['sample'] ?? '') ?: 'Sample');
    }

    /** @return array{source: string, label?: string, value?: string, sample?: string} */
    private function cleanVar(array $var): array
    {
        $source = array_key_exists((string) ($var['source'] ?? ''), self::SOURCES) ? (string) $var['source'] : 'custom';

        return array_filter([
            'source' => $source,
            'label' => isset($var['label']) ? Str::limit((string) $var['label'], 40, '') : null,
            'value' => $source === 'fixed' ? Str::limit((string) ($var['value'] ?? ''), 500, '') : null,
            'sample' => isset($var['sample']) ? Str::limit((string) $var['sample'], 120, '') : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** A sensible first mapping for a template that just arrived. */
    private function defaultVariables(array $t): array
    {
        $isOtp = ($t['category'] ?? '') === 'AUTHENTICATION';
        $body = [];
        for ($i = 0, $n = WhatsAppTemplate::countVars($t['body'] ?? ''); $i < $n; $i++) {
            $body[] = $isOtp ? ['source' => 'otp_code'] : ['source' => 'custom', 'label' => 'Value '.($i + 1)];
        }

        $header = null;
        if (($t['header_format'] ?? null) === 'TEXT' && WhatsAppTemplate::countVars($t['header'] ?? '') > 0) {
            $header = ['source' => 'custom', 'label' => 'Heading'];
        } elseif (($t['header_format'] ?? null) === 'DOCUMENT') {
            // Meta's sample file link expires; a document header is the bill.
            $header = ['source' => 'bill_pdf'];
        } elseif (in_array($t['header_format'] ?? null, ['IMAGE', 'VIDEO'], true)) {
            $header = ['source' => 'template_image'];
        }

        $buttons = [];
        foreach ((array) ($t['buttons'] ?? []) as $i => $b) {
            $type = strtoupper((string) ($b['type'] ?? ''));
            // Meta lists a login-code button as a URL ending in the code.
            if ($type === 'OTP' || ($isOtp && in_array($type, ['COPY_CODE', 'ONE_TAP', 'URL'], true))) {
                $buttons[(string) $i] = ['source' => 'otp_code'];
            } elseif ($type === 'URL' && WhatsAppTemplate::countVars($b['url'] ?? '') > 0) {
                $buttons[(string) $i] = ['source' => 'shop_slug'];
            }
        }

        return ['header' => $header, 'body' => $body, 'buttons' => (object) $buttons];
    }

    /** Does the stored mapping still match the template's placeholders? */
    private function variablesFit(WhatsAppTemplate $template): bool
    {
        $vars = (array) $template->variables;

        return count((array) ($vars['body'] ?? [])) === WhatsAppTemplate::countVars($template->body);
    }
}
