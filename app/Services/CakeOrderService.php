<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\BusinessCakeSetting;
use App\Models\CakeDesign;
use App\Models\CakeOrder;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payouts\CakePaySettings;
use App\Services\Payouts\RouteService;
use App\Services\Payouts\RouteSettings;
use App\Services\WhatsApp\OrderWhatsAppService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Custom cakes. The customer builds a cake from the shop's own rates (or sends
 * photos of the cake they want); the shop accepts with a price, the customer
 * pays the shop's advance (online, or at the shop / by UPI and the shop marks
 * it), then the shop makes it: making → ready (with a photo) → handed over.
 *
 * Every price is worked out here from the shop's settings, never taken from
 * the client. Dates and slots are the shop's local time (app.business_timezone).
 */
class CakeOrderService
{
    public function __construct(
        private readonly RazorpayService $razorpay,
        private readonly OwnerAlertService $alerts,
        private readonly NotificationService $notifications,
        private readonly ImageStorageService $images,
    ) {}

    private function tz(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }

    /* ------------------------------------------------------------ */
    /* Settings, designs, days */
    /* ------------------------------------------------------------ */

    /** @return array<string, mixed> */
    public function presentSettings(BusinessCakeSetting $s, bool $forOwner = false): array
    {
        $on = fn (array $list) => $forOwner ? $list : array_values(array_filter($list, fn ($i) => $i['on']));

        return [
            'enabled' => (bool) $s->enabled,
            'flavours' => $on($s->flavourList()),
            'weights' => $s->weightList(),
            'eggless' => (bool) $s->eggless,
            'egglessExtra' => (float) $s->eggless_extra,
            'styles' => $on($s->styleList()),
            'shapes' => $on($s->shapeList()),
            'extras' => $on($s->extraList()),
            'leadHours' => $s->lead_hours,
            'slowLeadHours' => $s->slow_lead_hours,
            'maxPerDay' => $s->max_per_day,
            'maxDaysAhead' => $s->max_days_ahead,
            'closedDates' => $s->closedDates(),
            'slots' => $s->slotList(),
            'midnightSlot' => BusinessCakeSetting::MIDNIGHT_SLOT,
            'cancelHours' => $s->cancel_hours,
            'advanceMode' => $s->advance_mode,
            // listee: the advance is paid online through Listee Pay; shop: the shop takes it itself.
            'advanceVia' => $s->advance_via === 'shop' ? 'shop' : 'listee',
            'listeePay' => app(CakePaySettings::class)->all(),
            'pickup' => (bool) $s->pickup,
            'delivery' => (bool) $s->delivery,
            'deliveryFee' => (float) $s->delivery_fee,
            'midnight' => (bool) $s->midnight,
            'midnightFee' => (float) $s->midnight_fee,
            'priceMode' => $s->price_mode,
            'messageMax' => $s->message_max,
            'note' => $s->note,
        ];
    }

    /** Lowest price a design can be ordered at (cheapest flavour, its smallest weight). */
    public function designFromPrice(CakeDesign $d, BusinessCakeSetting $s): float
    {
        $prices = array_map(fn ($f) => $f['price'], array_filter($s->flavourList(), fn ($f) => $f['on']));
        $w = $this->smallestWeight($s, (float) $d->min_weight);
        $style = collect($s->styleList())->firstWhere('name', $d->style);
        $shape = collect($s->shapeList())->firstWhere('name', $d->shape);
        $stylePrice = $style ? ($style['perKg'] ? $style['price'] * $w : $style['price']) : 0;

        return round(($prices ? min($prices) : 0) * $w + $stylePrice + ($shape['price'] ?? 0) + (float) $d->extra);
    }

    private function smallestWeight(BusinessCakeSetting $s, float $min): float
    {
        foreach ($s->weightList() as $w) {
            if ($w >= $min) {
                return $w;
            }
        }

        return max($min, 0.5);
    }

    /** @return array<string, mixed> */
    public function presentDesign(CakeDesign $d, BusinessCakeSetting $s, bool $forOwner = false): array
    {
        return array_filter([
            'id' => $d->uuid,
            'name' => $d->name,
            'imageUrl' => $this->images->url($d->image_path),
            'thumbUrl' => $this->images->url($d->thumb_path ?? $d->image_path),
            'occasions' => array_values($d->occasions ?? []),
            'forWhom' => array_values($d->for_whom ?? []),
            'extra' => (float) $d->extra,
            'minWeight' => (float) $d->min_weight,
            'style' => $d->style,
            'shape' => $d->shape,
            'fromPrice' => $this->designFromPrice($d, $s),
            'active' => $forOwner ? (bool) $d->active : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The next days a customer can pick: closed by the shop, full (the shop's
     * cakes-a-day limit is taken), or open; with each day's booked count.
     *
     * @return list<array{date: string, state: string, booked: int, max: int}>
     */
    public function days(Business $business, BusinessCakeSetting $s, ?int $count = null): array
    {
        $today = now($this->tz())->startOfDay();
        $n = $count ?? min($s->max_days_ahead, 60);
        $last = $today->copy()->addDays($n);
        $booked = CakeOrder::where('business_id', $business->id)->booked()
            ->whereBetween('due_date', [$today->toDateString(), $last->toDateString()])
            ->selectRaw('due_date, COUNT(*) as n')->groupBy('due_date')->pluck('n', 'due_date')
            ->mapWithKeys(fn ($v, $k) => [Carbon::parse($k)->toDateString() => (int) $v]);
        $closed = array_flip($s->closedDates());

        $out = [];
        for ($i = 0; $i <= $n; $i++) {
            $d = $today->copy()->addDays($i)->toDateString();
            $b = (int) ($booked[$d] ?? 0);
            $out[] = [
                'date' => $d,
                'state' => isset($closed[$d]) ? 'closed' : ($b >= $s->max_per_day ? 'full' : 'open'),
                'booked' => $b,
                'max' => $s->max_per_day,
            ];
        }

        return $out;
    }

    /* ------------------------------------------------------------ */
    /* Price */
    /* ------------------------------------------------------------ */

    /**
     * Work out the price of a cake from the shop's own rates.
     *
     * @param  array<string, mixed>  $data
     * @return array{breakdown: list<array{label: string, amount: float}>, estimate: float, deliveryFee: float, leadHours: int, flavour: string, style: ?string, shape: ?string, extras: list<array{name: string, price: float, qty: int}>}
     */
    public function price(BusinessCakeSetting $s, array $data, ?CakeDesign $design): array
    {
        $fail = fn (string $field, string $msg) => throw ValidationException::withMessages([$field => [$msg]]);
        $find = fn (array $list, ?string $name) => $name === null ? null
            : collect($list)->first(fn ($i) => $i['on'] && mb_strtolower($i['name']) === mb_strtolower(trim($name)));

        $flavour = $find($s->flavourList(), $data['flavour'] ?? null) ?? $fail('flavour', 'Pick a flavour this shop makes.');
        $w = round((float) ($data['weight'] ?? 0), 2);
        if (! in_array($w, $s->weightList(), false)) {
            $fail('weight', 'Pick one of the sizes this shop makes.');
        }
        if ($design && $w < (float) $design->min_weight) {
            $fail('weight', 'This design needs at least '.BusinessCakeSetting::weightLabel((float) $design->min_weight).'.');
        }

        $kg = BusinessCakeSetting::weightLabel($w);
        $lines = [['label' => "{$flavour['name']} · {$kg}", 'amount' => round($flavour['price'] * $w, 2)]];
        if (! empty($data['eggless'])) {
            if (! $s->eggless) {
                $fail('eggless', 'This shop does not make eggless cakes.');
            }
            if ($s->eggless_extra > 0) {
                $lines[] = ['label' => 'Eggless', 'amount' => round($s->eggless_extra * $w, 2)];
            }
        }
        $style = filled($data['style'] ?? null) ? ($find($s->styleList(), $data['style']) ?? $fail('style', 'Pick a cake style this shop makes.')) : null;
        if ($style && $style['price'] > 0) {
            $lines[] = ['label' => $style['name'], 'amount' => round($style['perKg'] ? $style['price'] * $w : $style['price'], 2)];
        }
        $shape = filled($data['shape'] ?? null) ? ($find($s->shapeList(), $data['shape']) ?? $fail('shape', 'Pick a shape this shop makes.')) : null;
        if ($shape && $shape['price'] > 0) {
            $lines[] = ['label' => $shape['name'].' shape', 'amount' => $shape['price']];
        }
        if ($design && $design->extra > 0) {
            $lines[] = ['label' => 'Design · '.$design->name, 'amount' => (float) $design->extra];
        }
        $extras = [];
        foreach ($data['extras'] ?? [] as $e) {
            $item = $find($s->extraList(), is_array($e) ? ($e['name'] ?? null) : (string) $e);
            if ($item === null) {
                continue;
            }
            $qty = max(1, min(10, (int) (is_array($e) ? ($e['qty'] ?? 1) : 1)));
            $extras[] = ['name' => $item['name'], 'price' => $item['price'], 'qty' => $qty];
            $lines[] = ['label' => $item['name'].($qty > 1 ? " × {$qty}" : ''), 'amount' => round($item['price'] * $qty, 2)];
        }

        ['fee' => $fee, 'line' => $feeLine] = $this->fulfilmentFee($s, (string) ($data['fulfilment'] ?? 'pickup'));
        if ($feeLine !== null) {
            $lines[] = $feeLine;
        }

        $slow = ($style['slow'] ?? false) || ($shape && mb_strtolower($shape['name']) === 'two-tier');

        return [
            'breakdown' => $lines,
            'estimate' => round(array_sum(array_column($lines, 'amount'))),
            'deliveryFee' => $fee,
            'leadHours' => $slow ? max($s->slow_lead_hours, $s->lead_hours) : $s->lead_hours,
            'flavour' => $flavour['name'],
            'style' => $style['name'] ?? null,
            'shape' => $shape['name'] ?? null,
            'extras' => $extras,
        ];
    }

    /**
     * Pickup, delivery or midnight: is it on offer, and what does it cost?
     *
     * @return array{fee: float, line: ?array{label: string, amount: float}}
     */
    private function fulfilmentFee(BusinessCakeSetting $s, string $fulfilment): array
    {
        $fail = fn (string $msg) => throw ValidationException::withMessages(['fulfilment' => [$msg]]);
        if ($fulfilment === 'delivery') {
            $s->delivery || $fail('This shop does not deliver cakes.');
            $fee = (float) $s->delivery_fee;

            return ['fee' => $fee, 'line' => $fee > 0 ? ['label' => 'Delivery', 'amount' => $fee] : null];
        }
        if ($fulfilment === 'midnight') {
            $s->midnight || $fail('This shop does not do midnight delivery.');
            $fee = (float) $s->midnight_fee;

            return ['fee' => $fee, 'line' => $fee > 0 ? ['label' => 'Midnight delivery', 'amount' => $fee] : null];
        }
        $s->pickup || $fail('This shop only delivers cakes.');

        return ['fee' => 0.0, 'line' => null];
    }

    /** Start of a slot on a date, in the shop's time zone. */
    private function slotStart(string $date, string $slot): Carbon
    {
        return Carbon::parse($date.' '.substr($slot, 0, 5), $this->tz());
    }

    /** Check the day and the time window against the shop's rules. */
    private function checkWhen(Business $business, BusinessCakeSetting $s, string $date, string $slot, string $fulfilment, int $leadHours): Carbon
    {
        $fail = fn (string $field, string $msg) => throw ValidationException::withMessages([$field => [$msg]]);
        $today = now($this->tz())->startOfDay();
        $day = Carbon::parse($date, $this->tz())->startOfDay();
        if ($day->lt($today) || $day->gt($today->copy()->addDays($s->max_days_ahead))) {
            $fail('date', "Pick a day within the next {$s->max_days_ahead} days.");
        }
        if (in_array($date, $s->closedDates(), true)) {
            $fail('date', 'The shop is not taking cake orders on this day. Please pick another day.');
        }
        $ok = $fulfilment === 'midnight' ? $slot === BusinessCakeSetting::MIDNIGHT_SLOT : in_array($slot, $s->slotList(), true);
        if (! $ok) {
            $fail('slot', 'Pick one of the shop’s time slots.');
        }
        $start = $this->slotStart($date, $slot);
        if ($start->lt(now($this->tz())->addHours($leadHours))) {
            $fail('date', "This cake needs {$leadHours} hours to make. Please pick a later day or time.");
        }
        $booked = CakeOrder::where('business_id', $business->id)->booked()->whereDate('due_date', $date)->count();
        if ($booked >= $s->max_per_day) {
            $fail('date', 'The shop is fully booked on this day. Please pick another day.');
        }

        return $start;
    }

    /* ------------------------------------------------------------ */
    /* Customer */
    /* ------------------------------------------------------------ */

    /**
     * A customer sends a cake order. Photos are already validated images.
     *
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $photos
     */
    public function create(Business $business, User $customer, array $data, array $photos, ?UploadedFile $printPhoto, string $source): CakeOrder
    {
        $s = $business->cakeSettings();
        if (! $s->enabled || ! $business->customCakesAvailable()) {
            throw ValidationException::withMessages(['flavour' => ['This shop is not taking custom cake orders right now.']]);
        }
        // Quick order: a photo and/or a note, the day and pickup or delivery —
        // the shop works out the rest and sends the price.
        $quick = ($data['mode'] ?? 'design') === 'quick';
        $design = ! $quick && filled($data['designId'] ?? null)
            ? CakeDesign::where('business_id', $business->id)->where('uuid', $data['designId'])->where('active', true)->first()
            : null;
        if (! $quick && filled($data['designId'] ?? null) && $design === null) {
            throw ValidationException::withMessages(['designId' => ['This design is no longer available. Please pick another.']]);
        }
        $fulfilment = (string) ($data['fulfilment'] ?? 'pickup');
        if ($quick) {
            if (count($photos) === 0 && mb_strlen(trim((string) ($data['note'] ?? ''))) < 3) {
                throw ValidationException::withMessages(['note' => ['Add a photo of the cake or write what you want.']]);
            }
            ['fee' => $fee, 'line' => $feeLine] = $this->fulfilmentFee($s, $fulfilment);
            $priced = [
                'breakdown' => $feeLine ? [$feeLine] : [], 'estimate' => 0.0, 'deliveryFee' => $fee,
                'leadHours' => $s->lead_hours, 'flavour' => null, 'style' => null, 'shape' => null, 'extras' => [],
            ];
            $printPhoto = null;
        } else {
            $priced = $this->price($s, $data, $design);
        }
        if ($fulfilment !== 'pickup' && blank($data['address'] ?? null)) {
            throw ValidationException::withMessages(['address' => ['Add the delivery address.']]);
        }
        if ($priced['style'] !== null && mb_strtolower($priced['style']) === 'photo print' && $printPhoto === null) {
            throw ValidationException::withMessages(['printPhoto' => ['Add the photo to print on the cake.']]);
        }
        $message = trim((string) ($data['message'] ?? ''));
        if (mb_strlen($message) > $s->message_max) {
            throw ValidationException::withMessages(['message' => ["Keep the message to {$s->message_max} letters."]]);
        }
        $start = $this->checkWhen($business, $s, (string) $data['date'], (string) $data['slot'], $fulfilment, $priced['leadHours']);
        // Pay now: the shop's own price list sets the price and it takes an
        // advance online, so the customer pays straight away — no waiting
        // for the shop to send a price.
        $payNow = ! $quick && $this->instantPay($business, $s, $design !== null || count($photos) === 0)
            && (float) $priced['estimate'] > 0;
        $price = $payNow ? round((float) $priced['estimate']) : null;
        $advance = $payNow ? $this->advanceFor($s, (float) $price) : 0.0;
        $payNow = $payNow && $advance > 0;

        $dir = 'cakes/'.$business->id.'/orders';
        $stored = array_map(fn (UploadedFile $f) => $this->images->storeWithThumb($f, $dir), array_slice($photos, 0, 3));
        $print = $printPhoto ? $this->images->storeWithThumb($printPhoto, $dir, 1600, 400) : null;

        $order = DB::transaction(function () use ($business, $customer, $data, $design, $priced, $fulfilment, $message, $start, $stored, $print, $source, $quick, $s, $payNow, $price, $advance) {
            $number = (int) CakeOrder::where('business_id', $business->id)->lockForUpdate()->max('number');

            return CakeOrder::create([
                'number' => max(100, $number) + 1,
                'kind' => $quick ? 'quick' : 'design',
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'design_id' => $design?->id,
                'design_name' => $design?->name ?? (count($stored) > 0 ? 'My own design' : null),
                'name' => mb_substr(trim((string) ($data['name'] ?? $customer->name ?? 'Customer')), 0, 100),
                'phone' => $data['phone'] ?? $customer->phone,
                'occasion' => in_array($data['occasion'] ?? null, CakeOrder::OCCASIONS, true) ? $data['occasion'] : null,
                'for_whom' => in_array($data['forWhom'] ?? null, CakeOrder::FOR_WHOM, true) ? $data['forWhom'] : null,
                'age' => isset($data['age']) && $data['age'] !== '' ? max(1, min(120, (int) $data['age'])) : null,
                'flavour' => $priced['flavour'],
                'weight' => $quick ? null : round((float) $data['weight'], 2),
                'people' => isset($data['people']) && $data['people'] !== '' ? max(1, min(500, (int) $data['people'])) : null,
                'eggless' => ! empty($data['eggless']) && (! $quick || $s->eggless),
                'style' => $priced['style'],
                'shape' => $priced['shape'],
                'extras' => $priced['extras'] ?: null,
                'message' => $message !== '' ? $message : null,
                'print_photo_path' => $print['path'] ?? null,
                'photos' => $stored ?: null,
                'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 1000) : null,
                'fulfilment' => $fulfilment,
                'address' => $fulfilment !== 'pickup' ? mb_substr(trim((string) $data['address']), 0, 400) : null,
                'due_date' => (string) $data['date'],
                'slot' => (string) $data['slot'],
                'due_at' => $start->copy()->utc(),
                'breakdown' => $priced['breakdown'],
                'estimate' => $priced['estimate'],
                'delivery_fee' => $priced['deliveryFee'],
                'status' => $payNow ? 'accepted' : 'requested',
                'price' => $payNow ? $price : null,
                'advance_amount' => $payNow ? $advance : 0,
                'advance_status' => $payNow ? 'due' : 'none',
                'accepted_at' => $payNow ? now() : null,
                'source' => $source,
            ]);
        });

        if ($payNow) {
            // The shop hears (with WhatsApp) once the money is in — see announcePaid().
            $this->alert($order, 'New cake order · '.$order->name, $this->summary($order).' · '.$this->when($order).' · '
                .OwnerAlertService::money($order->price).' — waiting for the customer’s online payment.', 'info');
            $this->tell($order, 'Pay to book · '.$business->name, 'Pay the '.OwnerAlertService::money($advance).' advance to book your cake.');

            return $order->fresh('business');
        }

        $this->alert($order, 'New cake order · '.$order->name,
            $this->summary($order).' · '.$this->when($order).' · '.($quick ? 'set your price' : OwnerAlertService::money($order->estimate)).' — accept or decline in Cake orders.', 'warning',
            'new', 'you have a new cake order. Open it, set your price and send it to the customer.');
        $this->tell($order, 'Cake order sent · '.$business->name, 'The shop will check it and send you the price.',
            'placed', 'your cake order has reached the shop. They will check it and send you the price.');

        return $order->fresh('business');
    }

    /**
     * Whether this shop's customers can pay the advance online right now.
     * With "advance through Listee Pay" (the default) it only needs Listee's
     * gateway (and, with Route on, the shop's bank account); the old way
     * follows the shop's own online-payment switch.
     */
    public function onlineAdvance(Business $business): bool
    {
        if ($this->viaListee($business)) {
            return $this->razorpay->isConfigured() && app(RouteService::class)->onlineAllowed($business);
        }

        return (bool) (app(OrderPaymentService::class)->optionsFor($business)['onlineAvailable'] ?? false);
    }

    /**
     * Whether a design order at this shop is priced from its own price list and
     * paid online at once: auto prices, an advance (half or full) and online
     * payment working. $fromList is false for a cake from the customer's own photo.
     */
    public function instantPay(Business $business, BusinessCakeSetting $s, bool $fromList = true): bool
    {
        return $fromList && $s->price_mode !== 'quote' && in_array($s->advance_mode, ['half', 'full'], true)
            && $this->onlineAdvance($business);
    }

    /** The advance for a cake of $price under the shop's advance rule. */
    private function advanceFor(BusinessCakeSetting $s, float $price): float
    {
        return match ($s->advance_mode) {
            'full' => $price,
            'half' => ceil($price / 2),
            default => 0.0,
        };
    }

    /** The shop takes cake advances through Listee Pay (not by hand). */
    public function viaListee(Business $business): bool
    {
        return $business->cakeSettings()->advance_via !== 'shop';
    }

    /**
     * An online cake payment of $amount: the Listee Pay fee and GST, what the
     * customer pays and what the shop gets (admin → Payouts → cake fee).
     *
     * @return array<string, mixed>
     */
    public function feeSplit(float $amount): array
    {
        return app(CakePaySettings::class)->split($amount);
    }

    /** "₹500" or, when the customer bears the fee, "₹500 + ₹17.70 Listee Pay fee". */
    private function payText(CakeOrder $order, float $amount): string
    {
        $split = $this->feeSplit($amount);
        if ($split['payer'] === 'customer' && $split['feeTotal'] > 0 && $this->onlineAdvance($order->business)) {
            return OwnerAlertService::money($amount).' (+ '.OwnerAlertService::money($split['feeTotal']).' Listee Pay fee)';
        }

        return OwnerAlertService::money($amount);
    }

    /**
     * The customer changes their order before the advance is paid: the day,
     * pickup or delivery, flavour, size, message, a note, or more photos. The
     * order goes back to the shop as new, and the shop sends the price again.
     *
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $photos  photos to add (up to 3 in all)
     */
    public function update(CakeOrder $order, array $data, array $photos): CakeOrder
    {
        if (! $this->canEdit($order)) {
            throw ValidationException::withMessages(['status' => ['This order is booked now — call the shop to change it.']]);
        }
        $order->loadMissing(['business', 'design']);
        $business = $order->business;
        $s = $business->cakeSettings();
        $quick = $order->kind === 'quick';
        $fulfilment = (string) ($data['fulfilment'] ?? $order->fulfilment);
        $merged = [
            'flavour' => $data['flavour'] ?? $order->flavour,
            'weight' => $data['weight'] ?? $order->weight,
            'eggless' => array_key_exists('eggless', $data) ? (bool) $data['eggless'] : (bool) $order->eggless,
            'style' => $order->style,
            'shape' => $order->shape,
            'extras' => $order->extras ?? [],
            'fulfilment' => $fulfilment,
        ];
        if ($quick) {
            ['fee' => $fee, 'line' => $feeLine] = $this->fulfilmentFee($s, $fulfilment);
            $priced = [
                'breakdown' => $feeLine ? [$feeLine] : [], 'estimate' => 0.0, 'deliveryFee' => $fee, 'leadHours' => $s->lead_hours,
                'flavour' => filled($merged['flavour']) ? mb_substr(trim((string) $merged['flavour']), 0, 60) : null,
            ];
        } else {
            $priced = $this->price($s, $merged, $order->design);
        }
        $address = array_key_exists('address', $data) ? trim((string) $data['address']) : (string) $order->address;
        if ($fulfilment !== 'pickup' && $address === '') {
            throw ValidationException::withMessages(['address' => ['Add the delivery address.']]);
        }
        $message = array_key_exists('message', $data) ? trim((string) $data['message']) : (string) $order->message;
        if (mb_strlen($message) > $s->message_max) {
            throw ValidationException::withMessages(['message' => ["Keep the message to {$s->message_max} letters."]]);
        }
        $date = (string) ($data['date'] ?? $order->due_date->format('Y-m-d'));
        $slot = (string) ($data['slot'] ?? $order->slot);
        $start = $this->checkWhen($business, $s, $date, $slot, $fulfilment, $priced['leadHours']);

        $kept = $order->photos ?? [];
        $room = max(0, 3 - count($kept));
        $dir = 'cakes/'.$business->id.'/orders';
        $added = array_map(fn (UploadedFile $f) => $this->images->storeWithThumb($f, $dir), array_slice($photos, 0, $room));
        $note = array_key_exists('note', $data) ? trim((string) $data['note']) : (string) $order->note;

        $order->forceFill([
            'flavour' => $priced['flavour'],
            'weight' => $quick ? (isset($data['weight']) && (float) $data['weight'] > 0 ? round((float) $data['weight'], 2) : $order->weight) : round((float) $merged['weight'], 2),
            'eggless' => $merged['eggless'],
            'message' => $message !== '' ? $message : null,
            'note' => $note !== '' ? mb_substr($note, 0, 1000) : null,
            'fulfilment' => $fulfilment,
            'address' => $fulfilment !== 'pickup' ? mb_substr($address, 0, 400) : null,
            'due_date' => $date,
            'slot' => $slot,
            'due_at' => $start->copy()->utc(),
            'breakdown' => $priced['breakdown'],
            'estimate' => $priced['estimate'],
            'delivery_fee' => $priced['deliveryFee'],
            'photos' => array_merge($kept, $added) ?: null,
            'design_name' => $order->design_name ?? (count($added) > 0 ? 'My own design' : null),
            // Back to the shop: it checks the change and sends the price again.
            'status' => 'requested',
            'price' => null,
            'price_changed' => false,
            'advance_amount' => 0,
            'advance_status' => 'none',
            'accepted_at' => null,
            'edited_at' => now(),
        ])->save();

        $this->alert($order, 'Cake order changed · '.$order->code(), $order->name.' changed the order · '.$this->when($order).' — check it and send the price again.', 'warning',
            'edited', 'the customer changed their cake order. Check the changes and send the price again.');
        $this->tell($order, 'Changes sent · '.$business->name, 'The shop will check your changes and send the price again.');

        return $order->fresh('business');
    }

    /** The customer agrees to the shop's price when there is no advance to pay. */
    public function confirmPrice(CakeOrder $order): CakeOrder
    {
        if ($order->status !== 'accepted' || $order->advance_status === 'due') {
            throw ValidationException::withMessages(['status' => ['Nothing to confirm for this order.']]);
        }
        $order->forceFill(['status' => 'confirmed', 'confirmed_at' => now(), 'price_changed' => false])->save();
        $this->alert($order, 'Cake order confirmed · '.$order->code(), $order->name.' agreed to '.OwnerAlertService::money($order->total()).' · '.$this->when($order), 'info',
            'agreed', 'the customer agreed to your price. The order is confirmed.');

        return $order->fresh('business');
    }

    /** The customer cancels: free until the shop's window, then the advance stays with the shop. */
    public function cancelByCustomer(CakeOrder $order): CakeOrder
    {
        if (! in_array($order->status, ['requested', 'accepted', 'confirmed'], true)) {
            throw ValidationException::withMessages(['status' => ['The shop has started on this cake — call the shop to change it.']]);
        }
        $free = $this->freeCancel($order);
        $order->forceFill(['status' => 'cancelled', 'reason' => 'Cancelled by customer'])->save();
        $this->settleAdvance($order, $free);
        $this->refundBalance($order);
        $giveBack = $order->advance_status === 'return' ? ' Give back the '.OwnerAlertService::money($order->advance_amount).' advance.' : '';
        $this->alert($order, 'Cake order cancelled · '.$order->code(), $order->name.' · '.$this->when($order)
            .($giveBack !== '' ? ' ·'.$giveBack : ''), 'info',
            'cancelled', 'the customer cancelled this cake order.'.$giveBack);
        $this->tell($order, 'Cake order cancelled · '.$order->business->name, 'You cancelled this order.',
            'cancelled', 'you cancelled this cake order.'.match ($order->advance_status) {
                'refunded' => ' Your advance is being refunded.',
                'kept' => ' The advance stays with the shop as it was cancelled late.',
                'return' => ' The shop will give back your advance.',
                default => '',
            });

        return $order->fresh('business');
    }

    /** The customer looks at the finished-cake photo: love it, or ask for a change. */
    public function react(CakeOrder $order, string $reaction, ?string $note): CakeOrder
    {
        if ($order->finished_photo_path === null || ! in_array($order->status, ['making', 'ready'], true)) {
            throw ValidationException::withMessages(['reaction' => ['There is no cake photo to look at yet.']]);
        }
        $order->forceFill(['reaction' => $reaction, 'change_note' => $reaction === 'change' ? mb_substr(trim((string) $note), 0, 300) : null])->save();
        $reaction === 'change'
            ? $this->alert($order, 'Change asked · '.$order->code(), $order->name.': '.($order->change_note ?: 'please call the customer'), 'warning',
                'change', 'the customer asked for a change: '.($order->change_note ?: 'please call them').'.')
            : $this->alert($order, 'Customer loves the cake · '.$order->code(), $order->name.' approved the photo.', 'info',
                'loved', 'the customer loved the photo of the cake.');

        return $order->fresh('business');
    }

    private function freeCancel(CakeOrder $order): bool
    {
        $hours = $order->business->cakeSettings()->cancel_hours;

        return now()->lt($order->due_at->copy()->subHours($hours));
    }

    /* ------------------------------------------------------------ */
    /* Shop */
    /* ------------------------------------------------------------ */

    /**
     * The shop moves an order along. Actions: accept (with a price), decline,
     * advance (received at the shop), confirm (no advance), making, ready,
     * complete (balance collected), cancel.
     *
     * @param  array<string, mixed>  $data
     */
    public function act(CakeOrder $order, string $action, array $data = []): CakeOrder
    {
        $allowed = [
            'accept' => ['requested', 'accepted'],
            'decline' => ['requested'],
            'advance' => ['accepted'],
            'confirm' => ['accepted'],
            'making' => ['confirmed'],
            'ready' => ['confirmed', 'making'],
            'complete' => ['confirmed', 'making', 'ready'],
            'cancel' => ['accepted', 'confirmed', 'making', 'ready'],
        ];
        if (! in_array($order->status, $allowed[$action] ?? [], true)) {
            throw ValidationException::withMessages(['action' => ["A {$order->status} order can’t be moved to “{$action}”."]]);
        }
        $order->loadMissing('business');
        $s = $order->business->cakeSettings();

        switch ($action) {
            case 'accept':
                if ($order->advance_status === 'paid') {
                    throw ValidationException::withMessages(['price' => ['The advance is paid — the price can’t change now.']]);
                }
                $price = round((float) ($data['price'] ?? $order->estimate));
                if ($price <= 0) {
                    throw ValidationException::withMessages(['price' => ['Enter the price for this cake.']]);
                }
                $advance = $this->advanceFor($s, $price);
                $changed = abs($price - $order->estimate) >= 1;
                $confirmed = $advance <= 0 && ! $changed;
                // A quick (photo + note) order: the shop notes what it will make.
                if (filled($data['flavour'] ?? null)) {
                    $order->flavour = mb_substr(trim((string) $data['flavour']), 0, 60);
                }
                if (isset($data['weight']) && (float) $data['weight'] > 0) {
                    $order->weight = round(min(50, max(0.25, (float) $data['weight'])), 2);
                }
                $order->forceFill([
                    'price' => $price,
                    'price_changed' => $changed,
                    'advance_amount' => $advance,
                    'advance_status' => $advance > 0 ? 'due' : 'none',
                    'status' => $confirmed ? 'confirmed' : 'accepted',
                    'accepted_at' => now(),
                    'confirmed_at' => $confirmed ? now() : null,
                    'reason' => filled($data['reason'] ?? null) ? mb_substr((string) $data['reason'], 0, 200) : null,
                ])->save();
                $body = match (true) {
                    $advance > 0 => 'Price '.OwnerAlertService::money($price).'. Pay the '.OwnerAlertService::money($advance).' advance to confirm.',
                    $changed => 'The shop’s price is '.OwnerAlertService::money($price).'. Tap to confirm your order.',
                    default => 'Confirmed for '.$this->when($order).'. Pay '.OwnerAlertService::money($price).' at '.($order->fulfilment === 'pickup' ? 'pickup' : 'delivery').'.',
                };
                $this->tell($order, ($confirmed ? 'Cake order confirmed · ' : 'Cake order accepted · ').$order->business->name, $body,
                    'price', match (true) {
                        $advance > 0 => 'the shop has set the price at '.OwnerAlertService::money($price).'. Pay the '.$this->payText($order, $advance).' advance to book your cake.',
                        $changed => 'the shop has set the price at '.OwnerAlertService::money($price).'. Open the order to confirm it.',
                        default => 'your cake order is confirmed. Pay '.OwnerAlertService::money($price).' at '.($order->fulfilment === 'pickup' ? 'pickup' : 'delivery').'.',
                    });
                break;

            case 'decline':
                $order->forceFill(['status' => 'declined', 'reason' => mb_substr((string) ($data['reason'] ?? 'The shop can’t make this cake.'), 0, 200)])->save();
                $this->tell($order, 'Cake order not possible · '.$order->business->name, (string) $order->reason,
                    'declined', 'sorry, the shop can’t take this cake order. Reason: '.$order->reason);
                break;

            case 'advance':
                if ($s->advance_via === 'listee') {
                    throw ValidationException::withMessages(['action' => ['The advance comes through Listee Pay. The customer pays it in the app or on the website.']]);
                }
                $method = in_array($data['method'] ?? null, ['cash', 'upi', 'card'], true) ? $data['method'] : 'cash';
                $order->forceFill(['advance_status' => 'paid', 'advance_method' => $method, 'status' => 'confirmed', 'confirmed_at' => now(), 'price_changed' => false])->save();
                $this->tell($order, 'Advance received · '.$order->business->name, 'Your cake is booked for '.$this->when($order).'. Balance '.OwnerAlertService::money($order->balance()).'.',
                    'booked', 'the shop received your advance. Your cake is booked. Balance to pay: '.OwnerAlertService::money($order->balance()).'.');
                break;

            case 'confirm':
                $order->forceFill(['advance_status' => 'none', 'advance_amount' => 0, 'status' => 'confirmed', 'confirmed_at' => now(), 'price_changed' => false])->save();
                $this->tell($order, 'Cake order confirmed · '.$order->business->name, 'Booked for '.$this->when($order).'. Pay '.OwnerAlertService::money($order->total()).' at '.($order->fulfilment === 'pickup' ? 'pickup' : 'delivery').'.',
                    'confirmed', 'your cake order is confirmed. Pay '.OwnerAlertService::money($order->total()).' at '.($order->fulfilment === 'pickup' ? 'pickup' : 'delivery').'.');
                break;

            case 'making':
                $order->forceFill(['status' => 'making'])->save();
                $this->tell($order, 'Your cake is being made 🎂', $order->business->name.' has started on your '.$this->summary($order).'.');
                break;

            case 'ready':
                $order->forceFill(['status' => 'ready', 'ready_at' => now()])->save();
                $due = $order->balance() > 0
                    ? ' Balance '.OwnerAlertService::money($order->balance()).'.'.($this->onlineAdvance($order->business) ? ' Pay it in the app and skip the wait.' : '')
                    : '';
                $this->tell($order, 'Your cake is ready 🎉', $order->fulfilment === 'pickup'
                    ? 'Pick it up '.$this->when($order).'.'.$due
                    : 'It will reach you '.$this->when($order).'.'.$due,
                    'ready', 'your cake is ready'.($order->fulfilment === 'pickup' ? ' to pick up.' : ' and will reach you soon.').$due);
                break;

            case 'complete':
                $method = in_array($data['method'] ?? null, ['cash', 'upi', 'card', 'online'], true) ? $data['method'] : 'cash';
                $order->forceFill([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'balance_method' => $order->balance_paid_at !== null ? 'online' : ($order->balance() > 0 ? $method : null),
                ])->save();
                // The cake is handed over: held money goes on to the shop.
                $this->releaseHolds($order);
                $this->tell($order, 'Enjoy your cake! 🎂', 'Thank you for ordering from '.$order->business->name.'.',
                    'completed', 'thank you! Your cake order is complete. Enjoy your cake.');
                break;

            case 'cancel':
                $order->forceFill(['status' => 'cancelled', 'reason' => mb_substr((string) ($data['reason'] ?? 'Cancelled by the shop'), 0, 200)])->save();
                $this->settleAdvance($order, true);
                $this->refundBalance($order);
                $this->tell($order, 'Cake order cancelled · '.$order->business->name, $order->reason.($order->advance_status === 'refunded' ? ' Your advance is being refunded.' : ''),
                    'cancelled', 'the shop cancelled your cake order. Reason: '.$order->reason.($order->advance_status === 'refunded' ? ' Your advance is being refunded.' : ''));
                break;
        }

        return $order->fresh('business');
    }

    /** The shop adds a photo of the finished cake (the customer sees it). */
    public function finishedPhoto(CakeOrder $order, UploadedFile $photo): CakeOrder
    {
        if (! in_array($order->status, ['confirmed', 'making', 'ready', 'completed'], true)) {
            throw ValidationException::withMessages(['photo' => ['Accept and confirm the order first.']]);
        }
        $stored = $this->images->storeWithThumb($photo, 'cakes/'.$order->business_id.'/done');
        $this->images->delete($order->finished_photo_path);
        if ($order->finished_thumb_path !== $order->finished_photo_path) {
            $this->images->delete($order->finished_thumb_path);
        }
        $order->forceFill(['finished_photo_path' => $stored['path'], 'finished_thumb_path' => $stored['thumb'], 'reaction' => null, 'change_note' => null])->save();
        $order->loadMissing('business');
        $this->tell($order, 'See your cake 📸', $order->business->name.' added a photo of your cake. Tap to see it.',
            'photo', 'the shop added a photo of your cake. Open the order to see it and tell them if you like it.');

        return $order->fresh('business');
    }

    /** Give back (online) or note an advance when an order is dropped. */
    private function settleAdvance(CakeOrder $order, bool $free): void
    {
        if ($order->advance_status === 'due') {
            $order->forceFill(['advance_status' => 'none'])->save();

            return;
        }
        if ($order->advance_status !== 'paid') {
            return;
        }
        if (! $free) {
            $order->forceFill(['advance_status' => 'kept'])->save();
            // The advance is the shop's to keep: let it go to the shop.
            $this->releaseHolds($order, 'cake_order');

            return;
        }
        if ($order->advance_method !== 'online') {
            // Paid at the shop: the shop hands it back.
            $order->forceFill(['advance_status' => 'return'])->save();

            return;
        }
        $payment = $this->cakePayment($order, 'cake_order');
        try {
            if ($payment?->gateway_payment_id) {
                $route = app(RouteService::class);
                $this->razorpay->refund($payment->gateway_payment_id, (int) $payment->amount_paise, ['cake_order' => $order->uuid], $route->reverses($payment));
                $payment->forceFill(['status' => PaymentStatus::Refunded])->save();
                $route->refunded($payment);
            }
            $order->forceFill(['advance_status' => 'refunded'])->save();
        } catch (\Throwable $e) {
            Log::error('Cake advance refund failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /** A cancelled cake whose balance was paid online: all of it goes back. */
    private function refundBalance(CakeOrder $order): void
    {
        if ($order->balance_paid_at === null || $order->balance_method === 'refunded') {
            return;
        }
        $payment = $this->cakePayment($order, 'cake_balance');
        try {
            if ($payment?->gateway_payment_id) {
                $route = app(RouteService::class);
                $this->razorpay->refund($payment->gateway_payment_id, (int) $payment->amount_paise, ['cake_order' => $order->uuid, 'part' => 'balance'], $route->reverses($payment));
                $payment->forceFill(['status' => PaymentStatus::Refunded])->save();
                $route->refunded($payment);
            }
            $order->forceFill(['balance_method' => 'refunded'])->save();
        } catch (\Throwable $e) {
            Log::error('Cake balance refund failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function cakePayment(CakeOrder $order, string $purpose): ?Payment
    {
        return Payment::where('cake_order_id', $order->id)->where('purpose', $purpose)
            ->where('status', PaymentStatus::Captured)->latest('id')->first();
    }

    /** Let the shop have cake money that was held (Route). */
    private function releaseHolds(CakeOrder $order, ?string $purpose = null): void
    {
        $route = app(RouteService::class);
        Payment::where('cake_order_id', $order->id)->where('status', PaymentStatus::Captured)->where('transfer_on_hold', true)
            ->when($purpose, fn ($q) => $q->where('purpose', $purpose))->get()
            ->each(fn (Payment $p) => $route->release($p));
    }

    /* ------------------------------------------------------------ */
    /* Online advance */
    /* ------------------------------------------------------------ */

    /**
     * Open Checkout for the advance, or (once the cake is booked) the balance.
     *
     * @return array<string, mixed>
     */
    public function checkout(CakeOrder $order, string $part = 'advance'): array
    {
        $order->loadMissing('business', 'customer');
        $balance = $part === 'balance';
        if ($balance) {
            if (! $this->canPayBalance($order) || ! $this->onlineAdvance($order->business)) {
                throw ValidationException::withMessages(['status' => ['There is no balance to pay online for this order.']]);
            }
            $amount = $order->balance();
        } else {
            if ($order->status !== 'accepted' || $order->advance_status !== 'due' || ! $this->onlineAdvance($order->business)) {
                throw ValidationException::withMessages(['status' => ['There is no advance to pay online for this order.']]);
            }
            $amount = (float) $order->advance_amount;
        }
        $purpose = $balance ? 'cake_balance' : 'cake_order';
        // The Listee Pay fee: on top for the customer, or out of the shop's share.
        $split = $this->feeSplit($amount);
        $charge = (float) $split['customerPays'];
        $paise = $this->razorpay->toPaise($charge);
        $remote = $this->razorpay->createOrder($paise, 'INR', 'cake_'.$order->business_id.'_'.$order->number.($balance ? '_bal' : ''), [
            'purpose' => $purpose,
            'cake_order_uuid' => (string) $order->uuid,
            'business_id' => (string) $order->business_id,
        ]);
        Payment::create([
            'business_id' => $order->business_id,
            'cake_order_id' => $order->id,
            'purpose' => $purpose,
            'created_by' => $order->customer_id,
            'gateway' => 'razorpay',
            'gateway_order_id' => (string) $remote['id'],
            'receipt' => (string) ($remote['receipt'] ?? ''),
            'status' => PaymentStatus::Created,
            'amount' => $charge,
            'fee_amount' => $split['feeTotal'],
            'amount_paise' => $paise,
            'currency' => 'INR',
        ]);
        $config = config('razorpay.checkout');

        return [
            'keyId' => $this->razorpay->publicKey(),
            'orderId' => (string) $remote['id'],
            'amount' => $paise,
            'currency' => 'INR',
            'name' => (string) ($order->business?->name ?? 'Listee'),
            'description' => ($balance ? 'Cake balance · ' : 'Cake advance · ').$order->code(),
            'logo' => $config['logo'] ?? null,
            'themeColor' => $config['theme_color'] ?? null,
            'prefill' => array_filter(['name' => $order->name, 'contact' => $order->phone, 'email' => $order->customer?->email]),
        ];
    }

    public function verify(CakeOrder $order, string $orderId, string $paymentId, string $signature): CakeOrder
    {
        $order = DB::transaction(function () use ($order, $orderId, $paymentId, $signature) {
            $payment = Payment::where('cake_order_id', $order->id)->where('gateway_order_id', $orderId)->lockForUpdate()->first();
            if ($payment === null) {
                throw ValidationException::withMessages(['razorpayOrderId' => ['We could not find this payment.']]);
            }
            if ($payment->status === PaymentStatus::Captured) {
                return $order->fresh();
            }
            if (! $this->razorpay->verifyPaymentSignature($orderId, $paymentId, $signature)) {
                throw ValidationException::withMessages(['razorpayPaymentId' => ['We could not verify this payment. If you were charged, it will be refunded.']]);
            }
            $remote = $this->razorpay->fetchPayment($paymentId);
            if (($remote['order_id'] ?? null) !== $orderId || (int) ($remote['amount'] ?? 0) !== (int) $payment->amount_paise) {
                throw ValidationException::withMessages(['razorpayPaymentId' => ['This payment does not match the order.']]);
            }
            $payment->forceFill(['gateway_payment_id' => $paymentId, 'gateway_signature' => $signature, 'status' => PaymentStatus::Captured, 'paid_at' => now()])->save();
            $this->markPaid($order, $payment);

            return $order;
        });
        $paid = Payment::where('cake_order_id', $order->id)->where('gateway_order_id', $orderId)->first();
        $this->announcePaid($order->fresh('business'), $paid?->purpose === 'cake_balance');

        return $order->fresh('business');
    }

    /** Can the customer pay what is left online now? */
    public function canPayBalance(CakeOrder $order): bool
    {
        return in_array($order->status, ['confirmed', 'making', 'ready'], true)
            && $order->balance_paid_at === null && $order->balance() >= 1;
    }

    /** Record a captured cake payment and send the shop its share (held until handover). */
    private function markPaid(CakeOrder $order, Payment $payment): void
    {
        if ($payment->purpose === 'cake_balance') {
            $order->forceFill(['balance_paid_at' => now(), 'balance_method' => 'online'])->save();
        } else {
            $this->markAdvancePaid($order);
        }
        // The shop's share is what was paid less the Listee Pay fee (+ GST).
        app(RouteService::class)->afterCapture($payment, (float) $payment->amount,
            app(RouteSettings::class)->holdCakes() && $order->status !== 'completed',
            round((float) $payment->amount - (float) $payment->fee_amount, 2));
    }

    private function markAdvancePaid(CakeOrder $order): void
    {
        $order->forceFill([
            'advance_status' => 'paid',
            'advance_method' => 'online',
            'status' => $order->status === 'accepted' ? 'confirmed' : $order->status,
            'confirmed_at' => $order->confirmed_at ?? now(),
            'price_changed' => false,
        ])->save();
    }

    private function announcePaid(CakeOrder $order, bool $balance = false): void
    {
        $order->loadMissing('business');
        // The whole order in one line, for both WhatsApp messages.
        $details = ' Order '.$order->code().': '.$this->summary($order).($order->design_name ? ' ('.$order->design_name.')' : '')
            .' · '.$this->when($order).' · '.($order->fulfilment === 'pickup' ? 'pickup' : 'delivery')
            .' · total '.OwnerAlertService::money($order->price ?? $order->estimate).'.';
        if ($balance) {
            $this->alert($order, 'Cake balance paid · '.$order->code(), $order->name.' paid the balance online · '.$this->when($order), 'info',
                'balance_paid', 'the customer paid the balance through Listee Pay. Nothing is left to collect.'.$details);
            $this->tell($order, 'Balance paid · '.$order->business->name, 'All paid. Just '.($order->fulfilment === 'pickup' ? 'pick up' : 'receive').' your cake '.$this->when($order).'.',
                'balance_paid', 'your balance payment is received. Nothing is left to pay.'.$details);

            return;
        }
        $this->alert($order, 'Cake advance paid · '.$order->code(), $order->name.' paid '.OwnerAlertService::money($order->advance_amount).' online · '.$this->when($order), 'info',
            'advance_paid', 'the customer paid the '.OwnerAlertService::money($order->advance_amount).' advance through Listee Pay. The order is booked.'.$details);
        $this->tell($order, 'Cake booked · '.$order->business->name, 'Advance paid. Your cake is booked for '.$this->when($order).'.',
            'advance_paid', 'your advance is paid and your cake is booked. Balance to pay: '.OwnerAlertService::money($order->balance()).'.'.$details);
    }

    /**
     * Razorpay webhook for cake advances (the browser may close before verify).
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(array $payload): string
    {
        $entity = $payload['payload']['payment']['entity'] ?? null;
        $refund = $payload['payload']['refund']['entity'] ?? null;
        $orderId = (string) (is_array($entity) ? ($entity['order_id'] ?? '') : '');
        if ($orderId === '' && is_array($refund)) {
            $pay = Payment::where('gateway_payment_id', (string) ($refund['payment_id'] ?? ''))->whereNotNull('cake_order_id')->first();

            return $pay ? 'cake_order_refund' : 'not_ours';
        }
        $payment = $orderId !== '' ? Payment::where('gateway_order_id', $orderId)->whereNotNull('cake_order_id')->first() : null;
        if ($payment === null) {
            return 'not_ours';
        }
        if (($payload['event'] ?? '') !== 'payment.captured' || $payment->status === PaymentStatus::Captured) {
            return 'cake_order';
        }
        $order = CakeOrder::with('business')->find($payment->cake_order_id);
        if ($order === null || (int) ($entity['amount'] ?? 0) !== (int) $payment->amount_paise) {
            return 'cake_order';
        }
        DB::transaction(function () use ($payment, $entity, $order): void {
            $payment->forceFill(['gateway_payment_id' => (string) ($entity['id'] ?? ''), 'status' => PaymentStatus::Captured, 'paid_at' => now()])->save();
            $this->markPaid($order, $payment);
        });
        $this->announcePaid($order->fresh(), $payment->purpose === 'cake_balance');

        return 'cake_order';
    }

    /* ------------------------------------------------------------ */
    /* Messages */
    /* ------------------------------------------------------------ */

    /** "1.5 kg Chocolate cake, eggless" */
    public function summary(CakeOrder $o): string
    {
        if ($o->weight === null || blank($o->flavour)) {
            // A quick order the shop has not filled in yet.
            return 'Cake from your '.(! empty($o->photos) ? 'photo' : 'note')
                .($o->people ? ", for {$o->people} people" : '').($o->eggless ? ', eggless' : '');
        }
        $kg = BusinessCakeSetting::weightLabel((float) $o->weight);

        return "{$kg} {$o->flavour} cake".($o->eggless ? ', eggless' : '');
    }

    /** "Thu 10 Dec, 4–6 pm" */
    public function when(CakeOrder $o): string
    {
        $date = Carbon::parse($o->due_date->toDateString(), $this->tz());

        return $date->format('D j M').', '.self::slotLabel($o->slot);
    }

    /** "16:00-18:00" → "4–6 pm" */
    public static function slotLabel(string $slot): string
    {
        [$a, $b] = array_pad(explode('-', $slot), 2, '');
        $fmt = function (string $hm): array {
            [$h, $m] = array_map('intval', array_pad(explode(':', $hm), 2, '0'));
            $ap = $h < 12 ? 'am' : 'pm';
            $h12 = (($h + 11) % 12) + 1;

            return [$m ? sprintf('%d:%02d', $h12, $m) : (string) $h12, $ap];
        };
        if ($slot === BusinessCakeSetting::MIDNIGHT_SLOT) {
            return 'midnight';
        }
        [$t1, $p1] = $fmt($a);
        [$t2, $p2] = $fmt($b);

        return $p1 === $p2 ? "{$t1}–{$t2} {$p2}" : "{$t1} {$p1}–{$t2} {$p2}";
    }

    /** Money came in: shop and customer both get the order on WhatsApp, whatever their switches say. */
    private static function paidStep(string $step): bool
    {
        return in_array($step, ['advance_paid', 'balance_paid'], true);
    }

    /** Tell the shop (in-app alert + push), and on WhatsApp when $wa is given. */
    private function alert(CakeOrder $order, string $title, string $body, string $severity, ?string $step = null, ?string $wa = null): void
    {
        $order->loadMissing('business');
        if ($step !== null && $wa !== null) {
            app(OrderWhatsAppService::class)->cakeToShop($order, $step, $wa, self::paidStep($step));
        }
        try {
            $this->alerts->raise($order->business, 'cake_order', $title, $body, $severity, [
                'cakeOrderId' => $order->uuid,
                'link' => '/business/cakes?order='.$order->uuid,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Tell the customer (in-app + push), and on WhatsApp when $wa is given. */
    private function tell(CakeOrder $order, string $title, string $body, ?string $step = null, ?string $wa = null): void
    {
        $order->loadMissing('customer');
        if ($step !== null && $wa !== null) {
            app(OrderWhatsAppService::class)->cakeToCustomer($order, $step, $wa, self::paidStep($step));
        }
        if ($order->customer === null) {
            return;
        }
        try {
            $this->notifications->notify($order->customer, NotificationType::OrderUpdate, $title, $body, [
                'link' => '/cake-orders/'.$order->uuid,
                'tag' => 'cake-'.$order->uuid,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /* ------------------------------------------------------------ */
    /* Output */
    /* ------------------------------------------------------------ */

    /** @return array<string, mixed> */
    public function present(CakeOrder $o, bool $forOwner = false): array
    {
        $o->loadMissing('business', 'design');
        $s = $o->business->cakeSettings();
        $free = $o->due_at->copy()->subHours($s->cancel_hours);
        $url = fn (?string $p) => $this->images->url($p);
        $kg = $o->weight !== null ? (float) $o->weight : null;
        $owesAdvance = $o->status === 'accepted' && $o->advance_status === 'due';
        $quick = $o->kind === 'quick';

        return array_filter([
            'id' => $o->uuid,
            'code' => $o->code(),
            'number' => $o->number,
            'status' => $o->status,
            'kind' => $quick ? 'quick' : 'design',
            'summary' => $this->summary($o),
            'name' => $o->name,
            'phone' => $o->phone,
            'occasion' => $o->occasion,
            'forWhom' => $o->for_whom,
            'age' => $o->age,
            'design' => $o->design_name ? array_filter([
                'id' => $o->design?->uuid,
                'name' => $o->design_name,
                'imageUrl' => $url($o->design?->image_path),
                'thumbUrl' => $url($o->design?->thumb_path ?? $o->design?->image_path),
            ], fn ($v) => $v !== null) : null,
            'flavour' => $o->flavour,
            'weight' => $kg,
            'people' => $o->people,
            'serves' => $kg !== null
                ? sprintf('%d–%d people', max(2, (int) round($kg * 8)), max(3, (int) round($kg * 10)))
                : ($o->people ? "{$o->people} people" : null),
            'eggless' => (bool) $o->eggless,
            'style' => $o->style,
            'shape' => $o->shape,
            'extras' => array_values($o->extras ?? []),
            'message' => $o->message,
            'printPhotoUrl' => $url($o->print_photo_path),
            'photos' => array_map(fn ($p) => ['url' => $url($p['path'] ?? null), 'thumbUrl' => $url($p['thumb'] ?? $p['path'] ?? null)], $o->photos ?? []),
            'note' => $o->note,
            'fulfilment' => $o->fulfilment,
            'address' => $o->address,
            'date' => $o->due_date->toDateString(),
            'slot' => $o->slot,
            'slotLabel' => self::slotLabel($o->slot),
            'when' => $this->when($o),
            'dueAt' => $o->due_at->toIso8601String(),
            'breakdown' => array_values($o->breakdown ?? []),
            'estimate' => (float) $o->estimate,
            'price' => $o->price !== null ? (float) $o->price : null,
            'total' => $o->total(),
            'deliveryFee' => (float) $o->delivery_fee,
            'priceChanged' => (bool) $o->price_changed,
            'needsQuote' => $quick || $s->price_mode === 'quote' || ($o->design_id === null && ! empty($o->photos)),
            'advanceAmount' => (float) $o->advance_amount,
            'advanceStatus' => $o->advance_status,
            'advanceMethod' => $o->advance_method,
            'balance' => $o->balance(),
            'balanceMethod' => $o->balance_method,
            'balancePaid' => $o->balance_paid_at !== null,
            'balancePaidAt' => $o->balance_paid_at?->toIso8601String(),
            'reason' => $o->reason,
            'finishedPhotoUrl' => $url($o->finished_photo_path),
            'finishedThumbUrl' => $url($o->finished_thumb_path ?? $o->finished_photo_path),
            'reaction' => $o->reaction,
            'changeNote' => $o->change_note,
            'source' => $o->source,
            'createdAt' => $o->created_at?->toIso8601String(),
            'acceptedAt' => $o->accepted_at?->toIso8601String(),
            'confirmedAt' => $o->confirmed_at?->toIso8601String(),
            'readyAt' => $o->ready_at?->toIso8601String(),
            'completedAt' => $o->completed_at?->toIso8601String(),
            'freeCancelUntil' => $free->toIso8601String(),
            'canCancel' => in_array($o->status, ['requested', 'accepted', 'confirmed'], true),
            // Customer side: how to pay the advance.
            'payOnline' => ! $forOwner && $owesAdvance ? $this->onlineAdvance($o->business) : null,
            'upiId' => ! $forOwner && $owesAdvance ? ($o->business->posSettings()->upi_id ?: null) : null,
            // Customer side: the balance can be paid online before pickup.
            'payBalanceOnline' => ! $forOwner && $this->canPayBalance($o) ? $this->onlineAdvance($o->business) : null,
            // Listee Pay: how the advance is taken and what the fee does to it.
            'pay' => $this->presentPay($o, $forOwner),
            'editedAt' => $o->edited_at?->toIso8601String(),
            'canEdit' => ! $forOwner ? $this->canEdit($o) : null,
            'business' => $forOwner ? null : [
                'slug' => $o->business->slug,
                'name' => $o->business->name,
                'phone' => $o->business->phone,
                'logoUrl' => $url($o->business->logo_path),
                'address' => $o->business->address,
            ],
        ], fn ($v) => $v !== null);
    }

    /**
     * Listee Pay for one order: advance via Listee Pay or by hand, and the fee
     * on the advance and on the balance, as the shop or the customer sees it.
     *
     * @return array<string, mixed>
     */
    private function presentPay(CakeOrder $o, bool $forOwner): array
    {
        $o->loadMissing('business');
        $online = $this->onlineAdvance($o->business);
        $advance = (float) $o->advance_amount;
        $balance = $o->balance();
        $paid = Payment::query()->where('cake_order_id', $o->id)->where('status', PaymentStatus::Captured)
            ->selectRaw('COALESCE(SUM(amount),0) as amount, COALESCE(SUM(fee_amount),0) as fee')->first();
        $s = app(CakePaySettings::class)->all();

        return [
            'via' => $this->viaListee($o->business) ? 'listee' : 'shop',
            'online' => $online,
            'feePayer' => $s['payer'],
            'feePercent' => $s['percent'],
            'gstPercent' => $s['gstPercent'],
            'advance' => $advance > 0 ? $this->feeSplit($advance) : null,
            'balance' => $balance > 0 ? $this->feeSplit($balance) : null,
            // What already came in online, and the fee inside it.
            'paidOnline' => round((float) ($paid->amount ?? 0), 2),
            'feePaid' => round((float) ($paid->fee ?? 0), 2),
        ];
    }

    /** The customer can still change the order: before the advance is paid and the cake is booked. */
    public function canEdit(CakeOrder $o): bool
    {
        return in_array($o->status, ['requested', 'accepted'], true) && $o->advance_status !== 'paid';
    }
}
