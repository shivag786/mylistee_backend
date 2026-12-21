<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\ShopCustomer;
use App\Models\ShopNextVisitOffer;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Next-visit offer on WhatsApp. After every POS bill that is paid and has the
 * customer's mobile, the shop's WhatsApp sends the paid bill together with a
 * one-time code for the next visit ("10% off, valid till 31 Dec"). The shop
 * sets the offer and switches it on or off; each message takes one utility
 * credit (or the ₹ price) from the shop's WhatsApp wallet, and with nothing
 * left it is not sent -- the shop sees why in its report.
 *
 * The code is a normal single-use coupon (kind comeback) the counter or the
 * customer types at checkout; the report shows who came back with it.
 */
class NextVisitService
{
    public const EVENT = 'next_visit_offer';

    public const PURPOSE = 'next_visit';

    public function __construct(
        private readonly WhatsAppEventService $events,
        private readonly WhatsAppShopWalletService $wallet,
        private readonly WhatsAppSettings $settings,
    ) {}

    public function offerFor(Business $business): ShopNextVisitOffer
    {
        return ShopNextVisitOffer::query()->firstOrNew(['business_id' => $business->id], [
            'active' => false,
            'discount_type' => 'percent',
            'value' => 10,
            'valid_days' => 15,
        ]);
    }

    /** @param  array<string, mixed>  $data  validated input */
    public function save(Business $business, array $data): ShopNextVisitOffer
    {
        $offer = $this->offerFor($business);
        $offer->fill([
            'active' => (bool) ($data['active'] ?? $offer->active),
            'discount_type' => $data['type'] ?? $offer->discount_type,
            'value' => $data['value'] ?? $offer->value,
            'max_off' => array_key_exists('maxOff', $data) ? $data['maxOff'] : $offer->max_off,
            'min_bill' => array_key_exists('minBill', $data) ? $data['minBill'] : $offer->min_bill,
            'min_order' => array_key_exists('minOrder', $data) ? $data['minOrder'] : $offer->min_order,
            'valid_days' => $data['validDays'] ?? $offer->valid_days,
        ]);
        // "Send my coupon": one of the shop's own coupons (null: the offer above).
        if (array_key_exists('couponId', $data)) {
            $offer->coupon_id = $data['couponId'] === null ? null : Coupon::query()
                ->where('business_id', $business->id)->whereNull('customer_id')
                ->where('kind', Coupon::KIND_CODE)->where('uuid', $data['couponId'])->value('id');
        }
        if ($offer->discount_type !== 'percent') {
            $offer->max_off = null;
        }
        $offer->save();

        return $offer;
    }

    /** Is the message ready on Listee's side (WhatsApp on, template approved)? */
    public function ready(): bool
    {
        return $this->events->templateFor(self::EVENT) !== null;
    }

    /**
     * This paid POS bill gets the next-visit message (the offer is on, the
     * bill has a mobile and is big enough). The plain paid-bill message is
     * then skipped, so the customer gets one message, not two.
     */
    public function covers(Order $order): bool
    {
        if ($order->source !== 'counter' || $order->paid_at === null || $order->business_id === null) {
            return false;
        }
        $offer = ShopNextVisitOffer::query()->where('business_id', $order->business_id)->first();
        if ($offer === null || ! $offer->active || ! $this->ready()) {
            return false;
        }
        if ($offer->min_order !== null && (float) $order->total < (float) $offer->min_order) {
            return false;
        }

        return $this->events->paymentPhone($order) !== null;
    }

    /**
     * After a POS bill is paid: give the code and send the message (after the
     * response, so the bill is never slowed down). One per bill.
     */
    public function afterPaid(Order $order): bool
    {
        if (! $this->covers($order)) {
            return false;
        }
        $ref = "order:{$order->uuid}:next_visit";
        if (WhatsAppMessage::query()->where('ref', $ref)->exists()) {
            return true;
        }
        $order->loadMissing('business');
        $offer = $this->offerFor($order->business);
        $phone = (string) $this->events->paymentPhone($order);
        $coupon = $this->couponFor($order, $offer, $phone);

        $context = $this->events->billContext($order, 'receipt') + [
            'next_offer' => $coupon->label(),
            'next_code' => $coupon->code,
            'next_valid_till' => $coupon->expires_at?->timezone(config('app.business_timezone'))->format('j M Y') ?? '',
        ];
        $context['customer_name'] = $context['customer_name'] ?? (ShopCustomer::query()
            ->where('business_id', $order->business_id)->where('phone', $phone)->value('name') ?: 'there');
        $template = $this->events->templateFor(self::EVENT);
        $templateId = $template->id;
        $businessId = $order->business_id;
        $orderId = $order->id;
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($templateId, $phone, self::PURPOSE, $context, $businessId, $ref, $orderId));

        return true;
    }

    /**
     * The shop's screen: the offer, whether it can go, credits left, and the
     * messages with how far each got and whether the customer came back.
     *
     * @param  array{days?: int, status?: string, page?: int}  $filters
     * @return array<string, mixed>
     */
    public function screen(Business $business, array $filters = []): array
    {
        $offer = $this->offerFor($business);
        $days = in_array((int) ($filters['days'] ?? 30), [1, 7, 30, 90], true) ? (int) ($filters['days'] ?? 30) : 30;
        $from = now(config('app.business_timezone'))->subDays($days - 1)->startOfDay()->utc();
        $base = WhatsAppMessage::query()->where('business_id', $business->id)->where('purpose', self::PURPOSE)->where('created_at', '>=', $from);

        $counts = (clone $base)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $n = fn (string $s) => (int) ($counts[$s] ?? 0);
        $orderIds = (clone $base)->whereNotNull('order_id')->pluck('order_id');
        $cameBack = Coupon::query()->whereIn('source_order_id', $orderIds)->where('used_count', '>', 0)->count();

        $status = (string) ($filters['status'] ?? '');
        $page = (clone $base)
            ->when($status === 'failed', fn ($q) => $q->where('status', 'failed'))
            ->when($status === 'read', fn ($q) => $q->where('status', 'read'))
            ->when($status === 'delivered', fn ($q) => $q->whereIn('status', ['delivered', 'read']))
            ->when($status === 'sent', fn ($q) => $q->whereIn('status', ['queued', 'sent']))
            ->latest('id')
            ->paginate(20, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $items = collect($page->items());
        $orders = DB::table('orders')->whereIn('id', $items->pluck('order_id')->filter())->pluck('token', 'id');
        $coupons = Coupon::query()->whereIn('source_order_id', $items->pluck('order_id')->filter())->get()->keyBy('source_order_id');
        $names = ShopCustomer::query()->where('business_id', $business->id)->whereIn('phone', $items->pluck('phone'))->pluck('name', 'phone');

        $credits = $this->wallet->credits($business);
        $left = $this->wallet->messagesLeft($business, 'utility');

        return [
            'offer' => [
                'active' => (bool) $offer->active,
                'type' => $offer->discount_type,
                'value' => (float) $offer->value,
                'maxOff' => $offer->max_off !== null ? (float) $offer->max_off : null,
                'minBill' => $offer->min_bill !== null ? (float) $offer->min_bill : null,
                'minOrder' => $offer->min_order !== null ? (float) $offer->min_order : null,
                'validDays' => (int) $offer->valid_days,
                'label' => $offer->label(),
                'saved' => $offer->exists,
                // The shop's coupon this offer sends, and whether it can still go.
                'coupon' => $offer->coupon_id && $offer->coupon ? [
                    'id' => $offer->coupon->uuid,
                    'code' => $offer->coupon->code,
                    'title' => $offer->coupon->title,
                    'label' => $offer->coupon->label(),
                    'expiresAt' => $offer->coupon->expires_at?->toIso8601String(),
                    'live' => $offer->liveCoupon() !== null,
                ] : null,
            ],
            // The shop's own coupons to pick from.
            'coupons' => Coupon::query()->where('business_id', $business->id)->whereNull('customer_id')
                ->where('kind', Coupon::KIND_CODE)->latest('id')->get()
                ->filter(fn (Coupon $c) => $c->isLive())
                ->map(fn (Coupon $c) => ['id' => $c->uuid, 'code' => $c->code, 'title' => $c->title, 'label' => $c->label(), 'expiresAt' => $c->expires_at?->toIso8601String()])
                ->values()->all(),
            'ready' => $this->ready(),
            'whatsappOn' => $this->settings->active(),
            'shopPays' => $this->wallet->enabled(),
            'credits' => $credits,
            'balance' => $this->wallet->balance($business),
            'price' => $this->wallet->price('utility'),
            'messagesLeft' => $left === PHP_INT_MAX ? null : $left,
            'blockedReason' => $this->wallet->lowReason($business, 'utility'),
            'preview' => $this->preview($business, $offer),
            'totals' => [
                'days' => $days,
                'sent' => $n('queued') + $n('sent') + $n('delivered') + $n('read'),
                'delivered' => $n('delivered') + $n('read'),
                'read' => $n('read'),
                'failed' => $n('failed'),
                'cameBack' => $cameBack,
            ],
            'messages' => $items->map(function (WhatsAppMessage $m) use ($orders, $coupons, $names): array {
                $coupon = $m->order_id ? ($coupons[$m->order_id] ?? null) : null;

                return [
                    'id' => $m->uuid,
                    'phone' => $m->phone,
                    'name' => $names[$m->phone] ?? null,
                    'orderToken' => $m->order_id ? ($orders[$m->order_id] ?? null) : null,
                    'status' => $m->status,
                    'error' => $m->status === 'failed' ? $m->error : null,
                    'code' => $coupon?->code,
                    'validTill' => $coupon?->expires_at?->toIso8601String(),
                    'used' => $coupon !== null && $coupon->used_count > 0,
                    'paidWith' => (int) $m->shop_credits > 0 ? '1 credit' : ((float) $m->shop_charge > 0 ? '₹'.WhatsAppShopWalletService::money((float) $m->shop_charge) : null),
                    'at' => $m->created_at?->toIso8601String(),
                ];
            })->values()->all(),
            'page' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ];
    }

    /** What the customer reads, with sample values. */
    private function preview(Business $business, ShopNextVisitOffer $offer): string
    {
        $till = now(config('app.business_timezone'))->addDays((int) $offer->valid_days)->format('j M Y');
        $preset = collect(WhatsAppTemplateService::PRESETS)->firstWhere('key', 'next_visit');
        $template = $this->events->templateFor(self::EVENT);
        $body = (string) ($template?->body ?: ($preset['body'] ?? ''));
        $coupon = $offer->liveCoupon();
        if ($coupon?->expires_at !== null) {
            $till = min($coupon->expires_at, now()->addDays((int) $offer->valid_days))->timezone(config('app.business_timezone'))->format('j M Y');
        }
        $values = ['Priya', $business->name, 'A12', '₹340', $offer->label(), 'NEXTAB12C', $till];

        return WhatsAppSender::render($body, $values);
    }

    private function couponFor(Order $order, ShopNextVisitOffer $offer, string $phone): Coupon
    {
        $existing = Coupon::query()->where('source_order_id', $order->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        do {
            $code = 'NEXT'.Str::upper(Str::random(5));
        } while (Coupon::query()->where('business_id', $order->business_id)->where('code', $code)->exists());

        // The shop's chosen coupon gives its terms (and its end date, if sooner);
        // the code itself stays one-time for this customer, so it can't be passed on.
        $from = $offer->liveCoupon();
        $expires = Carbon::now(config('app.business_timezone'))->addDays((int) $offer->valid_days)->endOfDay()->utc();
        if ($from?->expires_at !== null && $from->expires_at->lt($expires)) {
            $expires = $from->expires_at->copy()->utc();
        }

        return Coupon::create([
            'business_id' => $order->business_id,
            'customer_id' => $order->customer_id,
            'code' => $code,
            'title' => $from !== null ? "Next visit · {$from->code}" : 'Next visit offer',
            'kind' => Coupon::KIND_COMEBACK,
            'discount_type' => $from?->discount_type ?? $offer->discount_type,
            'value' => $from?->value ?? $offer->value,
            'max_discount' => $from !== null ? $from->max_discount : $offer->max_off,
            'min_bill' => $from !== null ? $from->min_bill : $offer->min_bill,
            'per_customer_limit' => 1,
            'usage_limit' => 1,
            'expires_at' => $expires,
            'source_order_id' => $order->id,
            'phone' => $phone,
        ]);
    }
}
