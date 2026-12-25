<?php

namespace App\Services\WhatsApp;

use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\Payment;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPack;
use App\Services\AuditService;
use App\Services\RazorpayService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A shop's own WhatsApp balance — Listee's WhatsApp revenue. The shop
 * recharges with a pack (Listee's Razorpay), and every bill message, payment
 * request, offer or test it sends takes the admin's per-message price from
 * the balance. A message Meta could not deliver is refunded.
 *
 * `businesses.whatsapp_balance` is the balance a send checks and takes from
 * (under a row lock, so two sends never spend the same rupee);
 * `whatsapp_shop_entries` is its history.
 *
 * Recharge uses the same handshake as AI packs: checkout → Razorpay Checkout →
 * verify, with the webhook as the safety net. Payments carry purpose
 * `whatsapp_credit` so no other handler touches them.
 */
class WhatsAppShopWalletService
{
    public const PURPOSE = 'whatsapp_credit';

    /** Messages the shop pays for. Login codes, order updates and Listee's own messages stay on Listee. */
    public const SHOP_PAID = ['order_payment', 'order_receipt', 'next_visit', 'shop_order_alert', 'order_update_customer', 'campaign', 'shop_test', 'game_won'];

    public const KIND_LABELS = [
        'recharge' => 'Recharge',
        'charge' => 'Message',
        'refund' => 'Refund (not delivered)',
        'credit' => 'Added by Listee',
        'adjust' => 'Correction by Listee',
    ];

    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly RazorpayService $razorpay,
        private readonly AuditService $audit,
    ) {}

    /** Shops pay for their own messages (admin switch). */
    public function enabled(): bool
    {
        return $this->settings->shopBilling();
    }

    /** Does the shop pay for a message sent for this purpose? */
    public function charges(?int $businessId, string $purpose): bool
    {
        return $businessId !== null && $this->enabled() && in_array($purpose, self::SHOP_PAID, true);
    }

    /** What the shop pays for one message of a category (₹, GST included). */
    public function price(string $category): float
    {
        $prices = $this->settings->shopPrices();

        return (float) ($prices[strtolower($category)] ?? $prices['utility']);
    }

    /** @return array{utility: float, marketing: float} */
    public function prices(): array
    {
        return $this->settings->shopPrices();
    }

    public function balance(Business|int $business): float
    {
        $id = $business instanceof Business ? $business->id : $business;

        return round((float) DB::table('businesses')->where('id', $id)->value('whatsapp_balance'), 2);
    }

    /** Utility message credits bought in packs (one bill / next-visit message each). */
    public function credits(Business|int $business): int
    {
        $id = $business instanceof Business ? $business->id : $business;

        return (int) DB::table('businesses')->where('id', $id)->value('whatsapp_credits');
    }

    /** How many messages of a category the shop can pay for: utility credits first, then the ₹ balance. */
    public function messagesLeft(Business|int $business, string $category): int
    {
        $price = $this->price($category);
        $fromBalance = $price > 0 ? (int) floor(($this->balance($business) + 0.0001) / $price) : PHP_INT_MAX;
        if (strtolower($category) !== 'utility' || $fromBalance === PHP_INT_MAX) {
            return $fromBalance;
        }

        return $this->credits($business) + $fromBalance;
    }

    /** Why the shop can't pay for one more message of this category, or null when it can. */
    public function lowReason(Business|int $business, string $category): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        if (strtolower($category) === 'utility' && $this->credits($business) > 0) {
            return null;
        }
        $price = $this->price($category);
        $balance = $this->balance($business);
        if ($balance + 0.0001 >= $price) {
            return null;
        }

        return strtolower($category) === 'utility'
            ? 'Your WhatsApp balance is ₹'.self::money($balance).' and you have no credits left. Recharge or buy a credit pack to send (₹'.self::money($price).' or 1 credit a message).'
            : 'Your WhatsApp balance is ₹'.self::money($balance).'. Recharge to send (₹'.self::money($price).' a message).';
    }

    /**
     * Pay for one message before it goes out: a utility message takes one
     * credit when the shop has any, else the ₹ price from the balance.
     *
     * @return array{ok: bool, charge: float, credits: int}
     */
    public function take(int $businessId, string $category, ?int $messageId, string $note): array
    {
        if (strtolower($category) === 'utility') {
            $took = DB::transaction(function () use ($businessId, $messageId, $note): bool {
                $credits = (int) DB::table('businesses')->where('id', $businessId)->lockForUpdate()->value('whatsapp_credits');
                if ($credits < 1) {
                    return false;
                }
                $this->writeCredits($businessId, -1, $credits, 'charge', $note, $messageId);

                return true;
            });
            if ($took) {
                return ['ok' => true, 'charge' => 0.0, 'credits' => 1];
            }
        }
        $price = $this->price($category);

        return $this->reserve($businessId, $price, $messageId, $note)
            ? ['ok' => true, 'charge' => $price, 'credits' => 0]
            : ['ok' => false, 'charge' => 0.0, 'credits' => 0];
    }

    /**
     * Take the price of one message before it goes out. False when the
     * balance doesn't cover it.
     */
    public function reserve(int $businessId, float $amount, ?int $messageId, string $note): bool
    {
        if ($amount <= 0) {
            return true;
        }

        return DB::transaction(function () use ($businessId, $amount, $messageId, $note): bool {
            $balance = (float) DB::table('businesses')->where('id', $businessId)->lockForUpdate()->value('whatsapp_balance');
            if ($balance + 0.0001 < $amount) {
                return false;
            }
            $this->write($businessId, -$amount, $balance, 'charge', $note, $messageId);

            return true;
        });
    }

    /** Give back what a message cost the shop (it failed, or Meta could not deliver it). Safe to call twice. */
    public function refund(WhatsAppMessage $message): void
    {
        if ($message->business_id === null) {
            return;
        }
        DB::transaction(function () use ($message): void {
            $row = WhatsAppMessage::query()->whereKey($message->id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $charge = (float) ($row->shop_charge ?? 0);
            $credits = (int) ($row->shop_credits ?? 0);
            if ($charge <= 0 && $credits <= 0) {
                return;
            }
            $row->forceFill(['shop_charge' => 0, 'shop_credits' => 0])->save();
            if ($charge > 0) {
                $balance = (float) DB::table('businesses')->where('id', $row->business_id)->lockForUpdate()->value('whatsapp_balance');
                $this->write((int) $row->business_id, $charge, $balance, 'refund', 'Not delivered — money back', $row->id);
            }
            if ($credits > 0) {
                $have = (int) DB::table('businesses')->where('id', $row->business_id)->lockForUpdate()->value('whatsapp_credits');
                $this->writeCredits((int) $row->business_id, $credits, $have, 'refund', 'Not delivered — credit back', $row->id);
            }
        });
        $message->shop_charge = 0;
        $message->shop_credits = 0;
    }

    /** Add (or, with a minus sign, take back) money. Returns the new balance. */
    public function credit(Business $business, float $amount, string $kind, ?string $note = null, ?int $paymentId = null, ?User $by = null): float
    {
        $amount = round($amount, 2);
        if ($amount == 0.0) {
            return $this->balance($business);
        }

        return DB::transaction(function () use ($business, $amount, $kind, $note, $paymentId, $by): float {
            $balance = (float) DB::table('businesses')->where('id', $business->id)->lockForUpdate()->value('whatsapp_balance');
            $amount = max($amount, -$balance); // never below zero

            return $this->write($business->id, $amount, $balance, $kind, $note, null, $paymentId, $by?->id);
        });
    }

    /** Add (or, with a minus sign, take back) utility credits. Returns the credits left. */
    public function addCredits(Business $business, int $credits, string $kind, ?string $note = null, ?int $paymentId = null, ?User $by = null): int
    {
        if ($credits === 0) {
            return $this->credits($business);
        }

        return DB::transaction(function () use ($business, $credits, $kind, $note, $paymentId, $by): int {
            $have = (int) DB::table('businesses')->where('id', $business->id)->lockForUpdate()->value('whatsapp_credits');
            $credits = max($credits, -$have);

            return $this->writeCredits($business->id, $credits, $have, $kind, $note, null, $paymentId, $by?->id);
        });
    }

    /** The admin gives (or takes back) utility credits, e.g. a free starter pack. */
    public function grantCredits(Business $business, int $credits, User $admin, ?string $note = null): int
    {
        $left = $this->addCredits($business, $credits, $credits >= 0 ? 'credit' : 'adjust', $note ?: null, null, $admin);
        $this->audit->log($admin, 'whatsapp_credits.granted', $business,
            ($credits >= 0 ? "Added {$credits}" : 'Took back '.abs($credits)).' WhatsApp utility credits'.($note ? ": {$note}" : ''),
            ['credits' => $credits]);

        return $left;
    }

    /** The admin gives (or takes back) WhatsApp money, e.g. a free starter balance. */
    public function grant(Business $business, float $amount, User $admin, ?string $note = null): float
    {
        $balance = $this->credit($business, $amount, $amount >= 0 ? 'credit' : 'adjust', $note ?: null, null, $admin);
        $this->audit->log($admin, 'whatsapp_balance.granted', $business,
            ($amount >= 0 ? 'Added ₹'.self::money($amount) : 'Took back ₹'.self::money(abs($amount))).' WhatsApp balance'.($note ? ": {$note}" : ''),
            ['amount' => $amount]);

        return $balance;
    }

    // ── Packs & recharge ────────────────────────────────────────────────

    /** @return list<array<string, mixed>> packs on sale, in the admin's order */
    public function packsForSale(): array
    {
        return WhatsAppPack::query()->where('is_active', true)->orderBy('position')->orderBy('price')->get()
            ->map(fn (WhatsAppPack $p) => $this->presentPack($p))->all();
    }

    /** @return array<string, mixed> a pack, with what it buys at today's prices */
    public function presentPack(WhatsAppPack $p): array
    {
        $credit = (float) $p->credit;
        $prices = $this->prices();
        $utility = ($p->kind ?? 'balance') === 'utility';
        $credits = (int) ($p->credits ?? 0);

        return [
            'id' => $p->uuid,
            'name' => $p->name,
            'kind' => $utility ? 'utility' : 'balance',
            'price' => (float) $p->price,
            'credit' => $utility ? 0.0 : $credit,
            'credits' => $utility ? $credits : null,
            'perMessage' => $utility && $credits > 0 ? round((float) $p->price / $credits, 3) : null,
            'bonus' => $utility ? 0.0 : round(max(0, $credit - (float) $p->price), 2),
            'tag' => $p->tag,
            'billMessages' => $utility ? $credits : ($prices['utility'] > 0 ? (int) floor($credit / $prices['utility']) : null),
            'offerMessages' => $utility ? 0 : ($prices['marketing'] > 0 ? (int) floor($credit / $prices['marketing']) : null),
            'isActive' => $p->is_active,
            'position' => $p->position,
        ];
    }

    public function paymentsLive(): bool
    {
        return $this->razorpay->isConfigured();
    }

    /**
     * Open a Razorpay order for a pack.
     *
     * @return array<string, mixed> what Razorpay Checkout needs, plus payUrl for the app
     */
    public function checkout(Business $business, WhatsAppPack $pack, User $actor): array
    {
        if (! $pack->is_active) {
            throw ValidationException::withMessages(['packId' => ['This recharge pack is no longer on sale.']]);
        }
        if (! $this->razorpay->isConfigured()) {
            throw new RuntimeException('Online payments are not available right now. Please try again later.');
        }

        $amountPaise = $this->razorpay->toPaise((float) $pack->price);
        $receipt = Str::limit("rcpt_wa_{$business->id}_".now()->format('YmdHis'), 40, '');
        $order = $this->razorpay->createOrder($amountPaise, 'INR', $receipt, [
            'businessId' => (string) $business->uuid,
            'businessName' => Str::limit($business->name, 60, ''),
            'purpose' => self::PURPOSE,
            'pack' => $pack->name,
        ]);

        $payment = Payment::create([
            'business_id' => $business->id,
            'purpose' => self::PURPOSE,
            'created_by' => $actor->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => $order['id'],
            'receipt' => $receipt,
            'status' => PaymentStatus::Created,
            'amount' => $this->razorpay->toRupees($amountPaise),
            'amount_paise' => $amountPaise,
            'currency' => 'INR',
            'meta' => ['order' => $order, 'packId' => $pack->uuid, 'pack' => $pack->name, 'credit' => ($pack->kind ?? 'balance') === 'utility' ? 0.0 : (float) $pack->credit]
                + (($pack->kind ?? 'balance') === 'utility' ? ['credits' => (int) $pack->credits] : []),
        ]);

        return $this->checkoutOptions($payment, $business, $actor);
    }

    /**
     * Checkout options for a recharge already opened — the page the vendor app
     * opens in the browser (listee.org/recharge/{payment}).
     *
     * @return array<string, mixed>
     */
    public function checkoutOptions(Payment $payment, Business $business, ?User $actor = null): array
    {
        $credit = (float) ($payment->meta['credit'] ?? 0);
        $credits = (int) ($payment->meta['credits'] ?? 0);
        $pack = (string) ($payment->meta['pack'] ?? 'WhatsApp recharge');

        return [
            'paymentId' => $payment->uuid,
            'keyId' => $this->razorpay->publicKey(),
            'orderId' => $payment->gateway_order_id,
            'amount' => (int) $payment->amount_paise,
            'amountDisplay' => (float) $payment->amount,
            'credit' => $credit,
            'credits' => $credits,
            'pack' => $pack,
            'shop' => $business->name,
            'status' => $payment->status instanceof PaymentStatus ? $payment->status->value : (string) $payment->status,
            'currency' => 'INR',
            'name' => config('razorpay.checkout.name'),
            'description' => $credits > 0 ? "{$pack} · {$credits} WhatsApp utility credits" : "{$pack} · ₹".self::money($credit).' WhatsApp balance',
            'themeColor' => config('razorpay.checkout.theme_color'),
            'logo' => config('razorpay.checkout.logo'),
            'prefill' => [
                'name' => $business->owner_name ?: ($actor?->name ?? ''),
                'email' => $business->email ?: ($actor?->email ?? ''),
                'contact' => $business->phone ?: ($actor?->phone ?? ''),
            ],
            'notes' => ['businessName' => $business->name, 'pack' => $pack],
            'payUrl' => rtrim((string) config('app.frontend_url'), '/').'/recharge/'.$payment->uuid,
        ];
    }

    /**
     * The browser's handshake. Idempotent: a second call for a captured
     * payment adds nothing.
     *
     * @return array{credited: float, balance: float, creditsAdded: int, credits: int}
     */
    public function verify(Payment $payment, string $orderId, string $paymentId, string $signature): array
    {
        if ($payment->purpose !== self::PURPOSE || $payment->gateway_order_id !== $orderId) {
            throw ValidationException::withMessages(['orderId' => ['Payment not found.']]);
        }
        if (! $this->razorpay->verifyPaymentSignature($orderId, $paymentId, $signature)) {
            throw ValidationException::withMessages(['signature' => ['We could not confirm this payment. If money was taken it will be added within a few minutes.']]);
        }

        return DB::transaction(function () use ($payment, $orderId, $paymentId, $signature): array {
            $row = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if ($row->status === PaymentStatus::Captured) {
                return ['credited' => 0.0, 'balance' => $this->balance((int) $row->business_id), 'creditsAdded' => 0, 'credits' => $this->credits((int) $row->business_id)];
            }

            $remote = $this->razorpay->fetchPayment($paymentId);
            if (($remote['order_id'] ?? null) !== $orderId || (int) ($remote['amount'] ?? 0) !== (int) $row->amount_paise) {
                Log::error('WhatsApp recharge does not match its order', ['orderId' => $orderId, 'paymentId' => $paymentId]);
                throw ValidationException::withMessages(['orderId' => ['This payment does not match the order.']]);
            }

            $credited = $this->capture($row, $remote + ['signature' => $signature]);
            $added = (int) ($row->meta['credits'] ?? 0);

            return ['credited' => $credited, 'balance' => $this->balance((int) $row->business_id), 'creditsAdded' => $added, 'credits' => $this->credits((int) $row->business_id)];
        });
    }

    /** The shop's own recharge, found by Razorpay's order id. */
    public function findPayment(Business $business, string $orderId): ?Payment
    {
        return Payment::query()->where('business_id', $business->id)->where('purpose', self::PURPOSE)
            ->where('gateway_order_id', $orderId)->first();
    }

    /**
     * Webhook hand-off; 'not_ours' for anything that is not a WhatsApp recharge.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(array $payload): string
    {
        $event = (string) ($payload['event'] ?? '');
        $entity = $payload['payload']['payment']['entity'] ?? null;
        $orderId = is_array($entity) ? (string) ($entity['order_id'] ?? '') : '';
        if ($orderId === '' || ! in_array($event, ['payment.captured', 'order.paid', 'payment.failed'], true)) {
            return 'not_ours';
        }

        return DB::transaction(function () use ($event, $entity, $orderId): string {
            $payment = Payment::query()->where('gateway_order_id', $orderId)->where('purpose', self::PURPOSE)->lockForUpdate()->first();
            if ($payment === null) {
                return 'not_ours';
            }
            if ($payment->status === PaymentStatus::Captured) {
                return 'duplicate';
            }
            if ($event === 'payment.failed') {
                $payment->forceFill([
                    'status' => PaymentStatus::Failed,
                    'error_code' => (string) ($entity['error_code'] ?? 'PAYMENT_FAILED'),
                    'error_description' => (string) ($entity['error_description'] ?? 'The payment could not be completed.'),
                    'failed_at' => now(),
                ])->save();

                return 'failed';
            }
            if ((int) ($entity['amount'] ?? 0) !== (int) $payment->amount_paise) {
                Log::error('WhatsApp recharge webhook amount mismatch', ['orderId' => $orderId]);

                return 'mismatch';
            }
            $this->capture($payment, $entity);

            return 'captured';
        });
    }

    // ── Screens ─────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> the latest balance changes */
    public function entries(Business $business, int $limit = 20): array
    {
        return DB::table('whatsapp_shop_entries')
            ->where('business_id', $business->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($e) => [
                'amount' => (float) $e->amount,
                'balanceAfter' => (float) $e->balance_after,
                'unit' => $e->unit ?? 'inr',
                'kind' => $e->kind,
                'label' => self::KIND_LABELS[$e->kind] ?? ucfirst($e->kind),
                'note' => $e->note,
                'at' => $e->created_at ? Carbon::parse($e->created_at)->toIso8601String() : null,
            ])->all();
    }

    /** This month's messages the shop paid for, by how far they got. @return array<string, mixed> */
    public function month(Business $business): array
    {
        $rows = WhatsAppMessage::query()
            ->where('business_id', $business->id)
            ->whereIn('purpose', self::SHOP_PAID)
            ->where('created_at', '>=', now(config('app.business_timezone'))->startOfMonth()->utc())
            ->selectRaw('status, COUNT(*) as n, SUM(shop_charge) as spent, SUM(shop_credits) as credits')
            ->groupBy('status')
            ->get()
            ->keyBy('status');
        $n = fn (string $s) => (int) ($rows[$s]->n ?? 0);

        return [
            'sent' => $n('sent') + $n('delivered') + $n('read'),
            'delivered' => $n('delivered') + $n('read'),
            'read' => $n('read'),
            'failed' => $n('failed'),
            'spent' => round((float) $rows->sum('spent'), 2),
            'creditsUsed' => (int) $rows->sum('credits'),
        ];
    }

    public static function money(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.') ?: '0';
    }

    /** @param  array<string, mixed>  $remote */
    private function capture(Payment $payment, array $remote): float
    {
        $credit = round((float) ($payment->meta['credit'] ?? 0), 2);
        $payment->forceFill([
            'gateway_payment_id' => $remote['id'] ?? $payment->gateway_payment_id,
            'gateway_signature' => $remote['signature'] ?? $payment->gateway_signature,
            'status' => PaymentStatus::Captured,
            'method' => $remote['method'] ?? null,
            'paid_at' => now(),
            'meta' => array_merge($payment->meta ?? [], ['payment' => array_diff_key($remote, ['signature' => true])]),
        ])->save();

        $credits = (int) ($payment->meta['credits'] ?? 0);
        if ($credits > 0) {
            $have = (int) DB::table('businesses')->where('id', $payment->business_id)->lockForUpdate()->value('whatsapp_credits');
            $this->writeCredits((int) $payment->business_id, $credits, $have, 'recharge', (string) ($payment->meta['pack'] ?? 'Credit pack'), null, $payment->id);
        }
        if ($credit > 0) {
            $balance = (float) DB::table('businesses')->where('id', $payment->business_id)->lockForUpdate()->value('whatsapp_balance');
            $this->write((int) $payment->business_id, $credit, $balance, 'recharge', (string) ($payment->meta['pack'] ?? 'Recharge'), null, $payment->id);
        }
        Log::info('WhatsApp recharge paid', ['business' => $payment->business_id, 'credit' => $credit, 'credits' => $credits, 'paymentId' => $payment->id]);

        return $credit;
    }

    /** Move the balance and write the history line. Call inside a transaction with the row locked. */
    private function write(int $businessId, float $amount, float $balance, string $kind, ?string $note, ?int $messageId = null, ?int $paymentId = null, ?int $by = null): float
    {
        $after = round($balance + $amount, 2);
        DB::table('businesses')->where('id', $businessId)->update(['whatsapp_balance' => $after]);
        DB::table('whatsapp_shop_entries')->insert([
            'business_id' => $businessId,
            'amount' => round($amount, 2),
            'balance_after' => $after,
            'kind' => $kind,
            'message_id' => $messageId,
            'payment_id' => $paymentId,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'created_by' => $by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $after;
    }

    /** Move the utility credits and write the history line (unit credit). Call inside a transaction with the row locked. */
    private function writeCredits(int $businessId, int $credits, int $have, string $kind, ?string $note, ?int $messageId = null, ?int $paymentId = null, ?int $by = null): int
    {
        $after = max(0, $have + $credits);
        DB::table('businesses')->where('id', $businessId)->update(['whatsapp_credits' => $after]);
        DB::table('whatsapp_shop_entries')->insert([
            'business_id' => $businessId,
            'amount' => $credits,
            'balance_after' => $after,
            'kind' => $kind,
            'unit' => 'credit',
            'message_id' => $messageId,
            'payment_id' => $paymentId,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'created_by' => $by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $after;
    }
}
