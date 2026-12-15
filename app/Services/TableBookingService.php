<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\BusinessArea;
use App\Models\BusinessBookingSetting;
use App\Models\BusinessTable;
use App\Models\Payment;
use App\Models\TableBooking;
use App\Models\User;
use App\Services\Payouts\RouteService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Table booking from home. Every rule comes from the shop's own settings:
 * whether booking is on, slot length, how long a table is kept, how far ahead
 * and how many guests, auto-confirm or confirm-by-hand, and the advance (none,
 * per guest, fixed, or the add-ons). Times are the shop's local time
 * (app.business_timezone); stored as UTC.
 */
class TableBookingService
{
    public function __construct(
        private readonly RazorpayService $razorpay,
        private readonly OwnerAlertService $alerts,
        private readonly NotificationService $notifications,
    ) {}

    private function tz(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }

    /* ------------------------------------------------------------ */
    /* Floor plan */
    /* ------------------------------------------------------------ */

    /**
     * Areas with their tables, ready to draw. Customers see only active areas
     * and bookable, active tables; the owner sees everything.
     *
     * @return list<array<string, mixed>>
     */
    public function floor(Business $business, bool $forOwner = false): array
    {
        $areas = $business->areas()->when(! $forOwner, fn ($q) => $q->where('active', true))->get();
        $tables = $business->tables()
            ->when(! $forOwner, fn ($q) => $q->where('status', 'active')->where('bookable', true)->whereNotNull('area_id'))
            ->get()->groupBy('area_id');

        $out = [];
        foreach ($areas as $area) {
            $out[] = [
                'id' => $area->uuid,
                'name' => $area->name,
                'kind' => $area->kind,
                'width' => $area->width,
                'height' => $area->height,
                'active' => $area->active,
                'tables' => ($tables[$area->id] ?? collect())->map(fn (BusinessTable $t) => $this->tableRow($t))->values()->all(),
            ];
        }
        if ($forOwner) {
            // Tables made before the floor plan existed, waiting to be placed.
            $out[] = [
                'id' => null,
                'name' => 'Not placed yet',
                'kind' => 'unplaced',
                'width' => 0,
                'height' => 0,
                'active' => false,
                'tables' => ($tables[''] ?? $tables[null] ?? collect())->map(fn (BusinessTable $t) => $this->tableRow($t))->values()->all(),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function tableRow(BusinessTable $t): array
    {
        return [
            'id' => $t->uuid,
            'label' => $t->label,
            'seats' => (int) ($t->capacity ?? 2),
            'shape' => $t->shape ?: 'square',
            'x' => $t->pos_x,
            'y' => $t->pos_y,
            'rotation' => (int) $t->rotation,
            'tags' => array_values($t->tags ?? []),
            'bookable' => (bool) $t->bookable,
            'active' => $t->status === 'active',
        ];
    }

    /**
     * Save the whole floor plan from the editor in one go: areas (new, changed,
     * removed) and every table's area, place, shape, seats and tags.
     *
     * @param  list<array<string, mixed>>  $areas
     */
    public function saveFloor(Business $business, array $areas): void
    {
        DB::transaction(function () use ($business, $areas): void {
            $keepAreas = [];
            foreach (array_values($areas) as $i => $a) {
                $area = ! empty($a['id']) ? $business->areas()->where('uuid', $a['id'])->first() : null;
                $area ??= new BusinessArea(['business_id' => $business->id]);
                $area->fill([
                    'business_id' => $business->id,
                    'name' => mb_substr(trim((string) $a['name']), 0, 60),
                    'kind' => in_array($a['kind'] ?? '', BusinessArea::KINDS, true) ? $a['kind'] : 'indoor',
                    'width' => max(4, min(40, (int) ($a['width'] ?? 12))),
                    'height' => max(4, min(40, (int) ($a['height'] ?? 8))),
                    'sort_order' => $i,
                    'active' => (bool) ($a['active'] ?? true),
                ])->save();
                $keepAreas[] = $area->id;

                foreach (array_values($a['tables'] ?? []) as $j => $t) {
                    $table = ! empty($t['id']) ? $business->tables()->where('uuid', $t['id'])->first() : null;
                    $table ??= new BusinessTable(['business_id' => $business->id, 'status' => 'active']);
                    $table->fill([
                        'business_id' => $business->id,
                        'area_id' => $area->id,
                        'label' => mb_substr(trim((string) ($t['label'] ?? 'Table')), 0, 40),
                        'capacity' => max(1, min(50, (int) ($t['seats'] ?? 2))),
                        'shape' => in_array($t['shape'] ?? '', ['round', 'square', 'rect', 'booth', 'couple'], true) ? $t['shape'] : 'square',
                        'pos_x' => round(max(0, min($area->width, (float) ($t['x'] ?? 1))), 2),
                        'pos_y' => round(max(0, min($area->height, (float) ($t['y'] ?? 1))), 2),
                        'rotation' => ((int) ($t['rotation'] ?? 0)) % 360,
                        'tags' => array_values(array_slice(array_filter(array_map('strval', $t['tags'] ?? [])), 0, 6)),
                        'bookable' => (bool) ($t['bookable'] ?? true),
                        'sort_order' => $j,
                    ])->save();
                }
            }

            // Areas taken out of the plan: their tables go back to "not placed".
            $removed = $business->areas()->whereNotIn('id', $keepAreas)->pluck('id');
            if ($removed->isNotEmpty()) {
                $business->tables()->whereIn('area_id', $removed)->update(['area_id' => null]);
                BusinessArea::whereIn('id', $removed)->delete();
            }
        });
    }

    /* ------------------------------------------------------------ */
    /* Availability */
    /* ------------------------------------------------------------ */

    /** Opening window for a local date, from the booking settings or the shop hours. */
    private function window(Business $business, BusinessBookingSetting $s, string $date): array
    {
        $open = $s->open_time ?: ($business->opening_time ?: '10:00:00');
        $close = $s->close_time ?: ($business->closing_time ?: '22:00:00');
        $from = Carbon::parse("{$date} {$open}", $this->tz());
        $to = Carbon::parse("{$date} {$close}", $this->tz());
        if ($to->lte($from)) {
            $to->addDay(); // open past midnight
        }

        return [$from, $to];
    }

    /** Unpaid advances past the shop's hold time free their tables. */
    public function expireUnpaid(Business $business): void
    {
        $hold = max(5, (int) $business->bookingSettings()->hold_minutes);
        TableBooking::where('business_id', $business->id)
            ->where('status', 'pending')->where('advance_status', 'due')
            ->where('created_at', '<', now()->subMinutes($hold))
            ->update(['status' => 'cancelled', 'reason' => 'Advance not paid in time', 'advance_status' => 'none']);
    }

    /**
     * Slots for one local date with the tables still free in each.
     *
     * @return array{date: string, slots: list<array{time: string, startsAt: string, free: list<string>}>, closedReason: ?string}
     */
    public function availability(Business $business, string $date): array
    {
        $s = $business->bookingSettings();
        $day = Carbon::parse($date, $this->tz())->startOfDay();
        $today = now($this->tz())->startOfDay();

        if (! $s->enabled || $business->serviceSetting?->isCounter()) {
            return ['date' => $day->toDateString(), 'slots' => [], 'closedReason' => 'Table booking is not open at this shop yet.'];
        }
        if ($day->lt($today) || $day->gt($today->copy()->addDays($s->max_days_ahead))) {
            return ['date' => $day->toDateString(), 'slots' => [], 'closedReason' => "Bookings open up to {$s->max_days_ahead} days ahead."];
        }

        $this->expireUnpaid($business);
        [$from, $to] = $this->window($business, $s, $day->toDateString());
        $earliest = now($this->tz())->addMinutes($s->min_notice_minutes);
        $tables = $business->tables()->where('status', 'active')->where('bookable', true)->whereNotNull('area_id')->get(['id', 'uuid']);

        $bookings = TableBooking::query()->holding()->where('business_id', $business->id)
            ->where('starts_at', '<', $to->copy()->utc())->where('ends_at', '>', $from->copy()->subMinutes($s->duration_minutes)->utc())
            ->with('tables:id')->get(['id', 'starts_at', 'ends_at']);

        // Slots sit on the clock (10:00, 10:30…), even when the shop opens at 10:52.
        $step = max(15, $s->slot_minutes);
        $mins = $from->hour * 60 + $from->minute;
        $from = $from->copy()->startOfDay()->addMinutes((int) (ceil($mins / $step) * $step));

        $slots = [];
        for ($t = $from->copy(); $t->copy()->addMinutes($s->duration_minutes)->lte($to); $t->addMinutes($step)) {
            if ($t->lt($earliest)) {
                continue;
            }
            $end = $t->copy()->addMinutes($s->duration_minutes);
            $busy = [];
            foreach ($bookings as $b) {
                if ($b->starts_at->lt($end) && $b->ends_at->gt($t)) {
                    foreach ($b->tables as $bt) {
                        $busy[$bt->id] = true;
                    }
                }
            }
            $slots[] = [
                'time' => $t->format('H:i'),
                'startsAt' => $t->toIso8601String(),
                'free' => $tables->reject(fn ($tb) => isset($busy[$tb->id]))->pluck('uuid')->values()->all(),
            ];
        }

        return ['date' => $day->toDateString(), 'slots' => $slots, 'closedReason' => $slots === [] ? 'No times left on this day — try another date.' : null];
    }

    /* ------------------------------------------------------------ */
    /* Booking */
    /* ------------------------------------------------------------ */

    /**
     * Book tables. $data: date, time, guests, tableIds[], occasion?, occasionNote?,
     * addons? [{name, qty}], request?, name, phone. Returns the booking and, when
     * an advance is due and the gateway is set up, the Razorpay checkout.
     *
     * @param  array<string, mixed>  $data
     * @return array{booking: TableBooking, checkout: ?array<string, mixed>}
     */
    public function create(Business $business, ?User $customer, array $data, string $source, ?User $actor = null): array
    {
        $s = $business->bookingSettings();
        $byShop = in_array($source, ['phone', 'walkin'], true);
        if ((! $s->enabled || $business->serviceSetting?->isCounter()) && ! $byShop) {
            throw ValidationException::withMessages(['date' => ['Table booking is not open at this shop.']]);
        }
        $guests = (int) $data['guests'];
        if ($guests < 1 || ($guests > $s->max_guests && ! $byShop)) {
            throw ValidationException::withMessages(['guests' => ["This shop takes bookings for up to {$s->max_guests} guests. Call the shop for bigger groups."]]);
        }

        $start = Carbon::parse("{$data['date']} {$data['time']}", $this->tz());
        if (! $byShop) {
            $slot = collect($this->availability($business, $start->toDateString())['slots'])->firstWhere('time', $start->format('H:i'));
            if ($slot === null) {
                throw ValidationException::withMessages(['time' => ['This time is not available. Please pick another.']]);
            }
        }
        $end = $start->copy()->addMinutes($s->duration_minutes);

        // Add-ons: only the shop's own list, at the shop's own prices.
        $catalog = collect($s->addons ?? [])->keyBy(fn ($a) => mb_strtolower((string) ($a['name'] ?? '')));
        $addons = [];
        $addonsTotal = 0.0;
        foreach ($data['addons'] ?? [] as $a) {
            $item = $catalog->get(mb_strtolower((string) ($a['name'] ?? '')));
            $qty = max(1, min(10, (int) ($a['qty'] ?? 1)));
            if ($item === null) {
                continue;
            }
            $price = (float) ($item['price'] ?? 0);
            $addons[] = ['name' => (string) $item['name'], 'price' => $price, 'qty' => $qty, 'emoji' => $item['emoji'] ?? null];
            $addonsTotal += $price * $qty;
        }

        $advance = match ($s->advance_mode) {
            'per_guest' => $s->advance_amount * $guests,
            'fixed' => $s->advance_amount,
            'addons' => $addonsTotal,
            default => 0.0,
        };
        $advance = round(max(0, $advance), 2);
        $payOnline = ! $byShop && $advance > 0 && $this->razorpay->isConfigured()
            && app(RouteService::class)->onlineAllowed($business);

        $booking = DB::transaction(function () use ($business, $customer, $data, $source, $actor, $s, $guests, $start, $end, $addons, $addonsTotal, $advance, $payOnline, $byShop) {
            // Lock the chosen tables so two people can never book the same one.
            $tables = $business->tables()->whereIn('uuid', array_values(array_unique($data['tableIds'] ?? [])))
                ->where('status', 'active')->lockForUpdate()->get();
            if ($tables->isEmpty()) {
                throw ValidationException::withMessages(['tableIds' => ['Pick at least one table.']]);
            }
            if ($tables->sum(fn ($t) => (int) ($t->capacity ?? 2)) < $guests && ! $byShop) {
                throw ValidationException::withMessages(['tableIds' => ['These tables don’t seat '.$guests.'. Add another table or pick a bigger one.']]);
            }
            $clash = TableBooking::query()->holding()->where('business_id', $business->id)
                ->where('starts_at', '<', $end->copy()->utc())->where('ends_at', '>', $start->copy()->utc())
                ->whereHas('tables', fn ($q) => $q->whereIn('business_tables.id', $tables->pluck('id')))
                ->exists();
            if ($clash) {
                throw ValidationException::withMessages(['tableIds' => ['Someone just booked this table. Please pick another.']]);
            }

            $status = $byShop || ($s->auto_confirm && ! $payOnline) ? 'confirmed' : 'pending';
            $booking = TableBooking::create([
                'business_id' => $business->id,
                'customer_id' => $customer?->id,
                'area_id' => $tables->first()->area_id,
                'name' => mb_substr(trim((string) ($data['name'] ?? $customer?->name ?? 'Guest')), 0, 100),
                'phone' => $data['phone'] ?? $customer?->phone,
                'guests' => $guests,
                'starts_at' => $start->copy()->utc(),
                'ends_at' => $end->copy()->utc(),
                'occasion' => in_array($data['occasion'] ?? null, TableBooking::OCCASIONS, true) ? $data['occasion'] : null,
                'occasion_note' => filled($data['occasionNote'] ?? null) ? mb_substr(trim((string) $data['occasionNote']), 0, 120) : null,
                'addons' => $addons ?: null,
                'addons_total' => round($addonsTotal, 2),
                'request' => filled($data['request'] ?? null) ? mb_substr(trim((string) $data['request']), 0, 1000) : null,
                'status' => $status,
                'advance_amount' => $byShop ? 0 : $advance,
                'advance_status' => $payOnline ? 'due' : 'none',
                'source' => $source,
                'created_by' => $actor?->id,
                'decided_at' => $status === 'confirmed' ? now() : null,
            ]);
            $booking->tables()->attach($tables->pluck('id'));

            return $booking;
        });

        $checkout = $payOnline ? $this->checkout($booking) : null;
        if (! $payOnline && ! $byShop) {
            $this->announce($booking);
        }

        return ['booking' => $booking->fresh(['tables', 'area']), 'checkout' => $checkout];
    }

    /** @return array<string, mixed> */
    public function checkout(TableBooking $booking): array
    {
        $booking->loadMissing('business', 'customer');
        $paise = $this->razorpay->toPaise($booking->advance_amount);
        $remote = $this->razorpay->createOrder($paise, 'INR', 'tbk_'.$booking->code, [
            'purpose' => 'table_booking',
            'booking_uuid' => (string) $booking->uuid,
            'business_id' => (string) $booking->business_id,
        ]);
        Payment::create([
            'business_id' => $booking->business_id,
            'table_booking_id' => $booking->id,
            'purpose' => 'table_booking',
            'created_by' => $booking->customer_id,
            'gateway' => 'razorpay',
            'gateway_order_id' => (string) $remote['id'],
            'receipt' => (string) ($remote['receipt'] ?? ''),
            'status' => PaymentStatus::Created,
            'amount' => $booking->advance_amount,
            'amount_paise' => $paise,
            'currency' => 'INR',
        ]);
        $config = config('razorpay.checkout');

        return [
            'keyId' => $this->razorpay->publicKey(),
            'orderId' => (string) $remote['id'],
            'amount' => $paise,
            'currency' => 'INR',
            'name' => (string) ($booking->business?->name ?? 'Listee'),
            'description' => 'Table booking advance · '.$booking->code,
            'logo' => $config['logo'] ?? null,
            'themeColor' => $config['theme_color'] ?? null,
            'prefill' => array_filter(['name' => $booking->name, 'contact' => $booking->phone, 'email' => $booking->customer?->email]),
        ];
    }

    /** Settle the advance Checkout hands back. */
    public function verify(TableBooking $booking, string $orderId, string $paymentId, string $signature): TableBooking
    {
        $booking = DB::transaction(function () use ($booking, $orderId, $paymentId, $signature) {
            $payment = Payment::where('table_booking_id', $booking->id)->where('gateway_order_id', $orderId)->lockForUpdate()->first();
            if ($payment === null) {
                throw ValidationException::withMessages(['razorpayOrderId' => ['We could not find this payment.']]);
            }
            if ($payment->status === PaymentStatus::Captured) {
                return $booking->fresh();
            }
            if (! $this->razorpay->verifyPaymentSignature($orderId, $paymentId, $signature)) {
                throw ValidationException::withMessages(['razorpayPaymentId' => ['We could not verify this payment. If you were charged, it will be refunded.']]);
            }
            $remote = $this->razorpay->fetchPayment($paymentId);
            if (($remote['order_id'] ?? null) !== $orderId || (int) ($remote['amount'] ?? 0) !== (int) $payment->amount_paise) {
                throw ValidationException::withMessages(['razorpayPaymentId' => ['This payment does not match the booking.']]);
            }
            $payment->forceFill([
                'gateway_payment_id' => $paymentId,
                'gateway_signature' => $signature,
                'status' => PaymentStatus::Captured,
            ])->save();
            app(RouteService::class)->afterCapture($payment, (float) $payment->amount);

            $auto = $booking->business->bookingSettings()->auto_confirm;
            // Paid in time, or after the hold ran out but the tables are still free.
            $booking->forceFill([
                'advance_status' => 'paid',
                'status' => $auto ? 'confirmed' : 'pending',
                'decided_at' => $auto ? now() : null,
                'reason' => null,
            ])->save();

            return $booking;
        });

        $this->announce($booking);

        return $booking->fresh(['tables', 'area']);
    }

    /**
     * Razorpay webhook for booking advances: a capture settles the booking even
     * when the customer's browser closed before verify() ran. Returns
     * 'not_ours' for anything that is not a booking advance.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(array $payload): string
    {
        $entity = $payload['payload']['payment']['entity'] ?? null;
        $refund = $payload['payload']['refund']['entity'] ?? null;
        $orderId = (string) (is_array($entity) ? ($entity['order_id'] ?? '') : '');
        if ($orderId === '' && is_array($refund)) {
            $pay = Payment::where('gateway_payment_id', (string) ($refund['payment_id'] ?? ''))->whereNotNull('table_booking_id')->first();

            return $pay ? 'table_booking_refund' : 'not_ours';
        }
        $payment = $orderId !== '' ? Payment::where('gateway_order_id', $orderId)->whereNotNull('table_booking_id')->first() : null;
        if ($payment === null) {
            return 'not_ours';
        }
        if (($payload['event'] ?? '') !== 'payment.captured' || $payment->status === PaymentStatus::Captured) {
            return 'table_booking';
        }

        $booking = TableBooking::with('business')->find($payment->table_booking_id);
        if ($booking === null || (int) ($entity['amount'] ?? 0) !== (int) $payment->amount_paise) {
            return 'table_booking';
        }
        DB::transaction(function () use ($payment, $entity, $booking): void {
            $payment->forceFill(['gateway_payment_id' => (string) ($entity['id'] ?? ''), 'status' => PaymentStatus::Captured])->save();
            app(RouteService::class)->afterCapture($payment, (float) $payment->amount);
            $auto = $booking->business->bookingSettings()->auto_confirm;
            $booking->forceFill([
                'advance_status' => 'paid',
                'status' => in_array($booking->status, ['pending', 'cancelled'], true) ? ($auto ? 'confirmed' : 'pending') : $booking->status,
                'decided_at' => $auto ? now() : $booking->decided_at,
            ])->save();
        });
        $this->announce($booking->fresh());

        return 'table_booking';
    }

    /** Tell the shop about a new booking (and the customer when it is confirmed straight away). */
    private function announce(TableBooking $booking): void
    {
        $booking->loadMissing('business', 'customer');
        $when = $booking->starts_at->copy()->tz($this->tz())->format('D j M, g:i a');
        $occasion = $booking->occasion ? ' · '.ucfirst($booking->occasion) : '';
        try {
            $this->alerts->raise(
                $booking->business,
                'table_booking',
                ($booking->status === 'pending' ? 'Booking request: ' : 'New table booking: ').$booking->name.' · '.$booking->guests.' guests',
                $when.$occasion.($booking->status === 'pending' ? ' — confirm or decline in Bookings.' : ''),
                'info',
                ['bookingId' => $booking->uuid],
            );
        } catch (\Throwable $e) {
            report($e);
        }
        if ($booking->status === 'confirmed') {
            $this->tellCustomer($booking, 'Table booked at '.$booking->business->name, "{$when} · {$booking->guests} guests · Booking {$booking->code}");
        }
    }

    private function tellCustomer(TableBooking $booking, string $title, string $body): void
    {
        if ($booking->customer === null) {
            return;
        }
        try {
            $this->notifications->notify($booking->customer, NotificationType::OrderUpdate, $title, $body, [
                'link' => '/bookings/'.$booking->uuid,
                'tag' => 'booking-'.$booking->uuid,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The shop moves a booking along: confirm, decline, seated, completed,
     * no_show or cancel. Declining or cancelling refunds a paid advance.
     */
    public function transition(TableBooking $booking, string $to, ?string $reason = null): TableBooking
    {
        $allowed = [
            'pending' => ['confirmed', 'declined', 'cancelled'],
            'confirmed' => ['seated', 'no_show', 'cancelled', 'completed'],
            'seated' => ['completed'],
        ];
        if (! in_array($to, $allowed[$booking->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => ["A {$booking->status} booking cannot be marked {$to}."]]);
        }

        $booking->forceFill([
            'status' => $to,
            'reason' => $reason ? mb_substr($reason, 0, 200) : $booking->reason,
            'decided_at' => in_array($to, ['confirmed', 'declined'], true) ? now() : $booking->decided_at,
        ])->save();

        if (in_array($to, ['declined', 'cancelled'], true)) {
            $this->refund($booking);
        }
        if ($to === 'no_show' && $booking->advance_status === 'paid') {
            $booking->forceFill(['advance_status' => 'kept'])->save();
        }

        $booking->loadMissing('business');
        $when = $booking->starts_at->copy()->tz($this->tz())->format('D j M, g:i a');
        match ($to) {
            'confirmed' => $this->tellCustomer($booking, 'Booking confirmed · '.$booking->business->name, "{$when} · {$booking->guests} guests · Booking {$booking->code}"),
            'declined' => $this->tellCustomer($booking, 'Booking not possible · '.$booking->business->name, ($reason ?: 'The shop could not take this booking.').($booking->advance_status === 'refunded' ? ' Your advance is being refunded.' : '')),
            'cancelled' => $this->tellCustomer($booking, 'Booking cancelled · '.$booking->business->name, ($reason ?: 'The shop cancelled this booking.').($booking->advance_status === 'refunded' ? ' Your advance is being refunded.' : '')),
            default => null,
        };

        return $booking->fresh(['tables', 'area']);
    }

    /** The customer cancels: free until the shop's cancel window, after that the advance stays with the shop. */
    public function cancelByCustomer(TableBooking $booking): TableBooking
    {
        if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
            throw ValidationException::withMessages(['status' => ['This booking can no longer be cancelled.']]);
        }
        $hours = $booking->business->bookingSettings()->cancel_hours;
        $free = now()->lt($booking->starts_at->copy()->subHours($hours));

        $booking->forceFill(['status' => 'cancelled', 'reason' => 'Cancelled by customer'])->save();
        if ($free || $booking->advance_status !== 'paid') {
            $this->refund($booking);
        } else {
            $booking->forceFill(['advance_status' => 'kept'])->save();
        }

        try {
            $this->alerts->raise($booking->business, 'table_booking', 'Booking cancelled: '.$booking->name,
                $booking->starts_at->copy()->tz($this->tz())->format('D j M, g:i a').' · '.$booking->guests.' guests', 'info', ['bookingId' => $booking->uuid]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $booking->fresh(['tables', 'area']);
    }

    private function refund(TableBooking $booking): void
    {
        if ($booking->advance_status !== 'paid') {
            if ($booking->advance_status === 'due') {
                $booking->forceFill(['advance_status' => 'none'])->save();
            }

            return;
        }
        $payment = Payment::where('table_booking_id', $booking->id)->where('status', PaymentStatus::Captured)->latest('id')->first();
        try {
            if ($payment?->gateway_payment_id) {
                $this->razorpay->refund($payment->gateway_payment_id, (int) $payment->amount_paise, ['booking' => $booking->code], app(RouteService::class)->reverses($payment));
                $payment->forceFill(['status' => PaymentStatus::Refunded])->save();
                app(RouteService::class)->refunded($payment);
            }
            $booking->forceFill(['advance_status' => 'refunded'])->save();
        } catch (\Throwable $e) {
            Log::error('Table booking refund failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    /* ------------------------------------------------------------ */
    /* Output */
    /* ------------------------------------------------------------ */

    /** @return array<string, mixed> */
    public function present(TableBooking $b, bool $forOwner = false): array
    {
        $b->loadMissing('tables', 'area', 'business');
        $s = $b->business->bookingSettings();
        $local = $b->starts_at->copy()->tz($this->tz());

        return array_filter([
            'id' => $b->uuid,
            'code' => $b->code,
            'status' => $b->status,
            'name' => $b->name,
            'phone' => $b->phone,
            'guests' => $b->guests,
            'date' => $local->toDateString(),
            'time' => $local->format('H:i'),
            'startsAt' => $b->starts_at->toIso8601String(),
            'endsAt' => $b->ends_at->toIso8601String(),
            'area' => $b->area?->name,
            'areaKind' => $b->area?->kind,
            'tables' => $b->tables->map(fn ($t) => ['id' => $t->uuid, 'label' => $t->label, 'seats' => (int) $t->capacity])->values()->all(),
            'occasion' => $b->occasion,
            'occasionNote' => $b->occasion_note,
            'addons' => $b->addons ?? [],
            'addonsTotal' => $b->addons_total,
            'request' => $b->request,
            'advanceAmount' => $b->advance_amount,
            'advanceStatus' => $b->advance_status,
            'source' => $b->source,
            'reason' => $b->reason,
            'createdAt' => $b->created_at?->toIso8601String(),
            'business' => $forOwner ? null : ['slug' => $b->business->slug, 'name' => $b->business->name, 'phone' => $b->business->phone],
            'freeCancelUntil' => $b->starts_at->copy()->subHours($s->cancel_hours)->toIso8601String(),
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    public function presentSettings(BusinessBookingSetting $s): array
    {
        return [
            'enabled' => (bool) $s->enabled,
            'autoConfirm' => (bool) $s->auto_confirm,
            'slotMinutes' => $s->slot_minutes,
            'durationMinutes' => $s->duration_minutes,
            'minNoticeMinutes' => $s->min_notice_minutes,
            'maxDaysAhead' => $s->max_days_ahead,
            'maxGuests' => $s->max_guests,
            'advanceMode' => $s->advance_mode,
            'advanceAmount' => (float) $s->advance_amount,
            'cancelHours' => $s->cancel_hours,
            'holdMinutes' => $s->hold_minutes,
            'openTime' => $s->open_time ? substr((string) $s->open_time, 0, 5) : null,
            'closeTime' => $s->close_time ? substr((string) $s->close_time, 0, 5) : null,
            'addons' => array_values($s->addons ?? []),
            'note' => $s->note,
            'onlinePayment' => $this->razorpay->isConfigured(),
        ];
    }
}
