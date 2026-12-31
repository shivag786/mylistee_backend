<?php

namespace App\Services\Payouts;

use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\BusinessPayoutAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OwnerAlertService;
use App\Services\RazorpayService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Razorpay Route: every shop has its own linked account, and when a customer
 * pays a shop online the shop's share is transferred to it — Razorpay then
 * settles it straight into the shop's bank. Listee never holds the shop's
 * money; only Listee's share stays in Listee's account.
 *
 * - While the admin has Route off, nothing here runs and online payments work
 *   as before.
 * - While it is on, a shop takes online payments only once its account is
 *   active (see {@see self::onlineAllowed()}).
 * - Cake money is sent "on hold" and let go when the cake is handed over; a
 *   refund takes the shop's share back first (reverse_all).
 * - When Razorpay settles a shop's account, the payments in it turn to "In
 *   your bank" with the UTR, and the owner is told. The webhook does this at
 *   once; {@see self::sync()} catches whatever a webhook missed.
 */
class RouteService
{
    /** Statuses Razorpay reports for the Route product. */
    private const STATUSES = ['requested', 'needs_clarification', 'under_review', 'activated', 'suspended'];

    /** Razorpay's field names in the words of our form. */
    private const FIELD_LABELS = [
        'settlements.account_number' => 'Account number',
        'settlements.ifsc_code' => 'IFSC code',
        'settlements.beneficiary_name' => 'Account holder name',
        'legal_business_name' => 'Business name',
        'legal_info.pan' => 'Business PAN',
        'legal_info.gst' => 'GSTIN',
        'kyc.pan' => 'Owner’s PAN',
        'name' => 'Owner name',
    ];

    public function __construct(
        private readonly RazorpayService $razorpay,
        private readonly RouteSettings $settings,
        private readonly PaymentCosts $costs,
    ) {}

    public function on(): bool
    {
        return $this->settings->enabled() && $this->razorpay->isConfigured();
    }

    /** May shops add their bank account now? True before transfers are switched on, if the admin opened it. */
    public function open(): bool
    {
        return $this->settings->collecting() && $this->razorpay->isConfigured();
    }

    public function account(Business $business): ?BusinessPayoutAccount
    {
        return BusinessPayoutAccount::where('business_id', $business->id)->first();
    }

    /** May this shop's customers pay online? Without Route, as before. */
    public function onlineAllowed(Business $business): bool
    {
        return ! $this->on() || (bool) $this->account($business)?->active();
    }

    /** What the shop gets from an amount: all but the payment aggregator fee. */
    public function shopShare(float $amount): float
    {
        return round(max(0, $amount) * (100 - $this->settings->keepPercent()) / 100, 2);
    }

    /** The shop's bank account in short, for the Listee Pay page. @return array<string, mixed> */
    public function brief(Business $business): array
    {
        $acc = $this->account($business);

        return [
            'open' => $this->open(),
            'direct' => $this->on(),
            'status' => $acc?->status,
            'active' => (bool) $acc?->active(),
            'bankLast4' => $acc?->bank_last4,
        ];
    }

    /* ------------------------------------------------------------ */
    /* The shop's bank account */
    /* ------------------------------------------------------------ */

    /** @return array<string, mixed> */
    public function state(Business $business): array
    {
        $acc = $this->account($business);

        return [
            // Whether the bank form is open. Apps up to 1.7.0 read only this one.
            'routeOn' => $this->open(),
            // Whether payments already go straight to the shop.
            'direct' => $this->on(),
            'keepPercent' => $this->settings->keepPercent(),
            'holdCakes' => $this->settings->holdCakes(),
            'account' => $acc ? $this->presentAccount($acc) : null,
            // Filled in for a first-time form.
            'suggested' => $acc ? null : [
                'legalName' => (string) $business->name,
                'contactName' => (string) ($business->owner_name ?: $business->owner?->name ?: ''),
                'email' => (string) ($business->email ?: $business->owner?->email ?: ''),
                'phone' => $this->digits((string) ($business->phone ?: $business->owner?->phone ?: '')),
                'street' => (string) ($business->address ?? ''),
                'city' => (string) ($business->city ?? ''),
                'subcategory' => $this->guessSubcategory($business),
            ],
            'paidOut' => [
                'total' => (float) Payment::where('business_id', $business->id)->where('transfer_status', 'processed')->sum('transfer_amount'),
                'inBank' => (float) Payment::where('business_id', $business->id)->whereNotNull('transfer_id')->where('status', PaymentStatus::Captured)
                    ->where('settlement_status', 'settled')->sum('transfer_amount'),
                'onWay' => (float) Payment::where('business_id', $business->id)->where('status', PaymentStatus::Captured)->where('transfer_on_hold', false)
                    ->whereIn('transfer_status', ['pending', 'processed'])->whereNull('settlement_status')->sum('transfer_amount'),
                'onHold' => (float) Payment::where('business_id', $business->id)->where('transfer_on_hold', true)
                    ->whereIn('transfer_status', ['pending', 'processed'])->sum('transfer_amount'),
                'waiting' => (float) Payment::where('business_id', $business->id)->whereIn('transfer_status', ['waiting', 'failed'])->sum('transfer_amount'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function presentAccount(BusinessPayoutAccount $acc): array
    {
        return [
            'status' => $acc->status,
            'active' => $acc->active(),
            'created' => filled($acc->account_id),
            'legalName' => $acc->legal_name,
            'businessType' => $acc->business_type,
            'subcategory' => $acc->subcategory,
            'contactName' => $acc->contact_name,
            'email' => $acc->email,
            'phone' => $acc->phone,
            'street' => $acc->street,
            'city' => $acc->city,
            'state' => $acc->state,
            'postalCode' => $acc->postal_code,
            'panLast4' => $acc->pan_last4,
            'bankLast4' => $acc->bank_last4,
            'ifsc' => $acc->ifsc,
            'beneficiaryName' => $acc->beneficiary_name,
            'requirements' => array_values($acc->requirements ?? []),
            'error' => $acc->error,
            'activatedAt' => $acc->activated_at?->toIso8601String(),
            'updatedAt' => $acc->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The owner sends the shop's details and bank account. First time: create
     * the linked account, its stakeholder and the Route product, then add the
     * bank. Later: the bank account can change, and the other details too when
     * they are sent (Razorpay asked for a correction). Each step is saved as it
     * succeeds, so a retry picks up where a failure stopped.
     *
     * @param  array<string, mixed>  $data  validated
     *
     * @throws ValidationException
     */
    public function submit(Business $business, array $data): BusinessPayoutAccount
    {
        if (! $this->open()) {
            throw ValidationException::withMessages(['account' => ['Direct bank payouts are not open yet. Please try again later.']]);
        }

        $acc = $this->account($business) ?? new BusinessPayoutAccount(['business_id' => $business->id]);
        $created = filled($acc->account_id);
        $details = ! $created || filled($data['legalName'] ?? null);
        if ($details) {
            $pan = strtoupper(trim((string) ($data['pan'] ?? '')));
            $acc->fill([
                'legal_name' => trim((string) $data['legalName']),
                // Razorpay does not let these two change once the account exists.
                'business_type' => $created ? $acc->business_type : (string) $data['businessType'],
                'email' => $created ? $acc->email : strtolower(trim((string) $data['email'])),
                'subcategory' => (string) ($data['subcategory'] ?? $acc->subcategory ?? 'restaurant'),
                'contact_name' => trim((string) $data['contactName']),
                'phone' => $this->digits((string) $data['phone']),
                'street' => trim((string) $data['street']),
                'city' => trim((string) $data['city']),
                'state' => strtoupper(trim((string) $data['state'])),
                'postal_code' => (string) $data['postalCode'],
                'pan_last4' => $pan !== '' ? substr($pan, -4) : $acc->pan_last4,
            ]);
        }
        $acc->forceFill(['status' => $acc->status ?: 'draft', 'error' => null])->save();

        try {
            if (! filled($acc->account_id)) {
                $res = $this->razorpay->createLinkedAccount($this->accountPayload($business, $acc, $data));
                $acc->forceFill(['account_id' => (string) $res['id']])->save();
            } elseif ($details) {
                $this->razorpay->updateLinkedAccount($acc->account_id, Arr::only(
                    $this->accountPayload($business, $acc, $data),
                    ['phone', 'legal_business_name', 'customer_facing_business_name', 'profile', 'legal_info'],
                ));
            }
            if (! filled($acc->stakeholder_id)) {
                $res = $this->razorpay->createStakeholder($acc->account_id, $this->stakeholderPayload($acc, $data));
                $acc->forceFill(['stakeholder_id' => (string) ($res['id'] ?? '')])->save();
            } elseif ($created && $details) {
                $this->razorpay->updateStakeholder($acc->account_id, $acc->stakeholder_id, $this->stakeholderPayload($acc, $data));
            }
            if (! filled($acc->product_id)) {
                $res = $this->razorpay->requestRouteProduct($acc->account_id);
                $acc->forceFill(['product_id' => (string) $res['id']])->save();
                $this->applyProduct($acc, $res);
            }
            $res = $this->razorpay->updateRouteProduct($acc->account_id, $acc->product_id, [
                'settlements' => [
                    'account_number' => (string) $data['accountNumber'],
                    'ifsc_code' => strtoupper((string) $data['ifsc']),
                    'beneficiary_name' => trim((string) $data['beneficiaryName']),
                ],
            ]);
            $acc->forceFill([
                'bank_last4' => substr((string) $data['accountNumber'], -4),
                'ifsc' => strtoupper((string) $data['ifsc']),
                'beneficiary_name' => trim((string) $data['beneficiaryName']),
            ])->save();
            $this->applyProduct($acc, $res);
        } catch (Throwable $e) {
            $message = Str::limit($e->getMessage(), 280, '');
            $acc->forceFill(['error' => $message])->save();
            Log::warning('Route account setup failed', ['business' => $business->id, 'error' => $message]);

            throw ValidationException::withMessages(['account' => ['Razorpay did not accept this: '.$message]]);
        }

        return $acc->fresh();
    }

    /** Ask Razorpay where the shop's account stands. */
    public function refresh(Business $business): ?BusinessPayoutAccount
    {
        $acc = $this->account($business);
        if ($acc === null || ! filled($acc->product_id) || ! $this->razorpay->isConfigured()) {
            return $acc;
        }
        try {
            $this->applyProduct($acc, $this->razorpay->fetchRouteProduct($acc->account_id, $acc->product_id));
        } catch (Throwable $e) {
            $acc->forceFill(['error' => Str::limit($e->getMessage(), 280, '')])->save();
        }

        return $acc->fresh();
    }

    /** @param  array<string, mixed>  $product  Razorpay's product configuration */
    private function applyProduct(BusinessPayoutAccount $acc, array $product): void
    {
        $status = (string) ($product['activation_status'] ?? $acc->status);
        $this->setStatus($acc, in_array($status, self::STATUSES, true) ? $status : $acc->status, (array) ($product['requirements'] ?? []));
    }

    /** @param  list<array<string, mixed>>  $requirements */
    private function setStatus(BusinessPayoutAccount $acc, string $status, array $requirements): void
    {
        $before = $acc->status;
        $wasActive = $acc->active();
        $acc->forceFill([
            'status' => $status,
            'requirements' => array_values(array_map(fn ($r) => array_filter([
                'field' => (string) ($r['field_reference'] ?? ''),
                'reason' => (string) ($r['reason_code'] ?? ''),
                'description' => $this->requirementText($r),
                // Razorpay usually gives an API path here, which no one can open.
                'url' => preg_match('#^https?://#', (string) ($r['resolution_url'] ?? '')) ? (string) $r['resolution_url'] : null,
            ], fn ($v) => $v !== null && $v !== ''), array_filter($requirements, 'is_array'))) ?: null,
            'activated_at' => $status === 'activated' ? ($acc->activated_at ?? now()) : $acc->activated_at,
            'error' => $status === 'activated' ? null : $acc->error,
        ])->save();

        if (! $wasActive && $acc->active()) {
            // Money that came in while the account was being checked.
            $this->sendWaiting($acc->business);
        }
        if ($acc->business !== null && $before !== $status) {
            $alert = match ($status) {
                'activated' => ['Your bank account is verified', 'Razorpay approved it'.($acc->bank_last4 ? " (••••{$acc->bank_last4})" : '').'. Listee Pay money goes straight to this account.', 'info'],
                'needs_clarification' => ['Your bank details need a correction', 'Razorpay could not verify them. Open Bank & payouts, correct them and send again.', 'danger'],
                'suspended' => ['Razorpay stopped your payout account', 'Please contact Listee.', 'danger'],
                default => null,
            };
            if ($alert !== null) {
                app(OwnerAlertService::class)->raise($acc->business, 'payout_account', $alert[0], $alert[1], $alert[2], ['link' => '/business/payouts']);
            }
        }
    }

    /** @param  array<string, mixed>  $r  one of Razorpay's requirements */
    private function requirementText(array $r): string
    {
        $field = (string) ($r['field_reference'] ?? '');
        $label = self::FIELD_LABELS[$field] ?? ucfirst(trim(str_replace(['.', '_'], ' ', $field)));
        $why = (string) ($r['description'] ?? '') ?: ucfirst(str_replace('_', ' ', (string) ($r['reason_code'] ?? 'needed')));

        return $label !== '' ? "{$label}: {$why}" : $why;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function accountPayload(Business $business, BusinessPayoutAccount $acc, array $data): array
    {
        $pan = strtoupper(trim((string) ($data['pan'] ?? '')));
        $gst = strtoupper(trim((string) ($data['gst'] ?? '')));
        $street = mb_substr($acc->street, 0, 100);
        // Razorpay takes only letters, digits and spaces in a name.
        $shown = trim((string) preg_replace('/[^A-Za-z0-9 ]+/', ' ', Str::ascii((string) $business->name)));

        return array_filter([
            'email' => $acc->email,
            'phone' => $acc->phone,
            'type' => 'route',
            // No reference_id: Razorpay refuses it unless a separate feature is on.
            'notes' => ['shop' => (string) $business->id],
            'legal_business_name' => $acc->legal_name,
            'customer_facing_business_name' => $shown !== '' ? mb_substr($shown, 0, 200) : null,
            'business_type' => $acc->business_type,
            'contact_name' => $acc->contact_name,
            'profile' => [
                'category' => 'food',
                'subcategory' => $acc->subcategory,
                'addresses' => [
                    'registered' => array_filter([
                        'street1' => $street,
                        'street2' => mb_strlen($acc->street) > 100 ? mb_substr($acc->street, 100, 100) : $acc->city,
                        'city' => $acc->city,
                        'state' => $acc->state,
                        'postal_code' => $acc->postal_code,
                        'country' => 'IN',
                    ]),
                ],
            ],
            // A business PAN (4th letter not P) and GSTIN go with the account;
            // a personal PAN goes with the owner (stakeholder).
            'legal_info' => array_filter([
                'pan' => $pan !== '' && ($pan[3] ?? '') !== 'P' ? $pan : null,
                'gst' => $gst !== '' ? $gst : null,
            ]) ?: null,
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function stakeholderPayload(BusinessPayoutAccount $acc, array $data): array
    {
        $pan = strtoupper(trim((string) ($data['pan'] ?? '')));

        return array_filter([
            'name' => $acc->contact_name,
            'email' => $acc->email,
            'phone' => ['primary' => $acc->phone],
            'kyc' => $pan !== '' && ($pan[3] ?? '') === 'P' ? ['pan' => $pan] : null,
        ], fn ($v) => $v !== null);
    }

    private function guessSubcategory(Business $business): string
    {
        $name = mb_strtolower((string) ($business->category?->name ?? '').' '.$business->name);

        return Str::contains($name, ['bake', 'cake', 'pastry', 'sweet']) ? 'bakeries' : 'restaurant';
    }

    private function digits(string $phone): string
    {
        $d = preg_replace('/\D+/', '', $phone) ?? '';

        return strlen($d) > 10 && str_starts_with($d, '91') ? substr($d, -10) : $d;
    }

    /* ------------------------------------------------------------ */
    /* Transfers */
    /* ------------------------------------------------------------ */

    /**
     * A customer's payment to a shop was captured: send the shop its share
     * once the database has committed. $base is the part of the payment that
     * belongs to the shop (a convenience fee on top stays with Listee).
     */
    public function afterCapture(Payment $payment, float $base, bool $hold = false, ?float $share = null): void
    {
        if (! $this->on()) {
            return;
        }
        $id = $payment->id;
        DB::afterCommit(function () use ($id, $base, $share, $hold): void {
            $payment = Payment::find($id);
            if ($payment === null || $payment->transfer_status !== null) {
                return;
            }
            $charge = $this->gatewayCharge($payment);
            // A cake payment already worked out the shop's part (less the Listee Pay fee).
            $share = $share !== null ? max(0.0, round($share, 2)) : $this->shopShare($base);
            // Razorpay sends no more than what is left after its charge.
            $share = min($share, round(max(0.0, (float) $payment->amount - ($charge ?? $this->costs->gatewayEstimate((float) $payment->amount))), 2));
            $payment->forceFill(['transfer_amount' => $share, 'transfer_on_hold' => $hold, 'gateway_charge' => $charge])->save();
            $this->recordOnOrder($payment);
            $this->transfer($payment);
        });
    }

    /** Razorpay's charge on a payment, GST included, or null while it does not say. */
    private function gatewayCharge(Payment $payment): ?float
    {
        $fee = $payment->meta['payment']['fee'] ?? null;
        if ($fee === null && filled($payment->gateway_payment_id)) {
            try {
                $fee = $this->razorpay->fetchPayment((string) $payment->gateway_payment_id)['fee'] ?? null;
            } catch (Throwable) {
                // sync() asks again.
            }
        }

        return $fee !== null ? $this->razorpay->toRupees((int) $fee) : null;
    }

    /** The order shows the same fee and earning as the money really sent. */
    private function recordOnOrder(Payment $payment): void
    {
        $order = $payment->order_id ? Order::find($payment->order_id) : null;
        if ($order === null) {
            return;
        }
        $taken = round(max(0.0, (float) $order->online_amount - (float) $payment->transfer_amount), 2);
        $order->forceFill([
            'gateway_fee' => $taken,
            'platform_fee' => 0,
            'vendor_earning' => round(max(0.0, (float) $order->total - $taken), 2),
        ])->save();
    }

    /** Send (or re-send) a payment's transfer. Never throws. */
    public function transfer(Payment $payment): Payment
    {
        if (! $this->on() || $payment->status !== PaymentStatus::Captured || ! filled($payment->gateway_payment_id)
            || filled($payment->transfer_id) || $payment->transfer_amount === null) {
            return $payment;
        }
        $acc = BusinessPayoutAccount::where('business_id', $payment->business_id)->first();
        if ($acc === null || ! $acc->active()) {
            $payment->forceFill(['transfer_status' => 'waiting', 'transfer_error' => null])->save();

            return $payment;
        }
        $paise = $this->razorpay->toPaise((float) $payment->transfer_amount);
        if ($paise < 100) {
            $payment->forceFill(['transfer_status' => 'skipped'])->save();

            return $payment;
        }

        try {
            // A send that failed on our side may still have reached Razorpay.
            $sent = $payment->transfer_status === 'failed' ? collect($this->razorpay->paymentTransfers((string) $payment->gateway_payment_id))
                ->first(fn ($t) => ($t['recipient'] ?? null) === $acc->account_id && ! in_array($t['status'] ?? null, ['failed', 'reversed'], true)) : null;
            $res = $sent ?? $this->razorpay->transferPayment((string) $payment->gateway_payment_id, [
                'account' => $acc->account_id,
                'amount' => $paise,
                'currency' => 'INR',
                'notes' => array_filter(['payment' => (string) $payment->uuid, 'purpose' => (string) ($payment->purpose ?? 'customer_order')]),
                'on_hold' => (bool) $payment->transfer_on_hold,
            ]);
            $payment->forceFill([
                'transfer_id' => (string) ($res['id'] ?? ''),
                'transfer_status' => in_array($res['status'] ?? null, ['processed', 'failed'], true) ? $res['status'] : 'pending',
                'transfer_error' => null,
                'transferred_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $payment->forceFill(['transfer_status' => 'failed', 'transfer_error' => Str::limit($e->getMessage(), 280, '')])->save();
            Log::error('Route transfer failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
        }

        return $payment;
    }

    /** Let held money go to the shop (the cake was handed over, or the advance is the shop's to keep). */
    public function release(Payment $payment): void
    {
        if (! $payment->transfer_on_hold) {
            return;
        }
        if (! filled($payment->transfer_id)) {
            // Not sent yet: it will go without a hold.
            $payment->forceFill(['transfer_on_hold' => false])->save();

            return;
        }
        try {
            $this->razorpay->setTransferHold((string) $payment->transfer_id, false);
            // The two working days to the bank count from now.
            $payment->forceFill(['transfer_on_hold' => false, 'transfer_error' => null, 'transferred_at' => now()])->save();
        } catch (Throwable $e) {
            $payment->forceFill(['transfer_error' => Str::limit('Release failed: '.$e->getMessage(), 280, '')])->save();
            Log::error('Route release failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
        }
    }

    /** Should a refund of this payment take the shop's share back first? */
    public function reverses(Payment $payment): bool
    {
        return filled($payment->transfer_id) && in_array($payment->transfer_status, ['pending', 'processed'], true);
    }

    /** The payment was refunded: the transfer was reversed, or never goes out. */
    public function refunded(Payment $payment): void
    {
        if ($payment->transfer_status === null) {
            return;
        }
        $payment->forceFill([
            'transfer_status' => filled($payment->transfer_id) ? 'reversed' : 'cancelled',
            'transfer_on_hold' => false,
        ])->save();
    }

    /** Send everything that waited for this shop's account (or failed before). */
    public function sendWaiting(?Business $business): int
    {
        if ($business === null || ! $this->on()) {
            return 0;
        }
        $sent = 0;
        Payment::where('business_id', $business->id)->whereIn('transfer_status', ['waiting', 'failed'])
            ->whereNull('transfer_id')->where('status', PaymentStatus::Captured)->orderBy('id')->limit(200)->get()
            ->each(function (Payment $p) use (&$sent): void {
                $this->transfer($p);
                $sent += filled($p->transfer_id) ? 1 : 0;
            });

        return $sent;
    }

    /* ------------------------------------------------------------ */
    /* Reaching the bank */
    /* ------------------------------------------------------------ */

    /**
     * Take in how a transfer stands at Razorpay.
     *
     * @param  array<string, mixed>  $t  a transfer entity
     */
    private function applyTransfer(Payment $payment, array $t): void
    {
        if (in_array($payment->transfer_status, ['reversed', 'cancelled'], true)) {
            return;
        }
        $status = match ($t['status'] ?? null) {
            'processed', 'partially_reversed' => 'processed',
            'failed' => 'failed',
            'reversed' => 'reversed',
            default => $payment->transfer_status,
        };
        $failed = $status === 'failed';
        $payment->forceFill([
            'transfer_status' => $status,
            // A failed transfer is finished: let go of its id, so it can be sent again.
            'transfer_id' => $failed ? null : $payment->transfer_id,
            'transfer_error' => $failed ? Str::limit((string) ($t['error']['description'] ?? 'Transfer failed'), 280, '') : null,
            'transfer_checked_at' => now(),
            // Razorpay's charge for the transfer, as it reports it.
            'transfer_charge' => (int) ($t['fees'] ?? 0) > 0 ? $this->razorpay->toRupees((int) $t['fees']) : $payment->transfer_charge,
        ])->save();

        $settlement = (string) ($t['recipient_settlement_id'] ?? '');
        if ($settlement !== '') {
            $this->settle($settlement, null, $payment);
        } elseif (($t['settlement_status'] ?? null) === 'settled') {
            $this->markSettled($payment, null, null);
        }
    }

    /**
     * A settlement reached a shop's bank: every payment in it is "In your
     * bank" with the UTR, and the owner hears of it once.
     *
     * @return int payments of ours in it
     */
    private function settle(string $settlementId, ?string $utr, ?Payment $known = null): int
    {
        $transfers = $this->razorpay->settlementTransfers($settlementId);
        $payments = Payment::whereIn('transfer_id', array_filter(array_column($transfers, 'id')))->get()->keyBy('transfer_id');
        if ($known !== null && filled($known->transfer_id) && ! $payments->has($known->transfer_id)) {
            $payments->put($known->transfer_id, $known);
        }
        $details = collect($transfers)->pluck('recipient_settlement')->first(fn ($s) => is_array($s) && $s !== []);
        if (! in_array($details['status'] ?? null, [null, 'processed'], true)) {
            return $payments->count(); // not out yet, or the bank sent it back and Razorpay tries again
        }
        $utr = $utr ?: (filled($details['utr'] ?? null) ? (string) $details['utr'] : null);
        $new = $payments->filter(fn (Payment $p) => $this->markSettled($p, $settlementId, $utr));

        foreach ($new->groupBy('business_id') as $group) {
            $business = $group->first()->business;
            if ($business === null) {
                continue;
            }
            $amount = OwnerAlertService::money((float) $group->sum('transfer_amount'));
            $count = $group->count();
            app(OwnerAlertService::class)->raise(
                $business, 'payout_settled', "{$amount} sent to your bank",
                "Listee Pay money from {$count} ".($count === 1 ? 'payment' : 'payments').($utr ? " · UTR {$utr}" : '').'. It can take up to 3 hours to show in your account.',
                'info', ['link' => '/business/listee-pay'], dedupeKey: "payout:{$settlementId}",
            );
        }

        return $payments->count();
    }

    /** @return bool true when it was not settled before */
    private function markSettled(Payment $payment, ?string $settlementId, ?string $utr): bool
    {
        if ($payment->status !== PaymentStatus::Captured) {
            return false;
        }
        $new = $payment->settlement_status !== 'settled';
        $payment->forceFill([
            'transfer_status' => 'processed',
            'transfer_on_hold' => false,
            'settlement_status' => 'settled',
            'settled_at' => $payment->settled_at ?? now(),
            'settlement_ref' => $utr ?? $payment->settlement_ref,
            'transfer_settlement_id' => $settlementId ?? $payment->transfer_settlement_id,
        ])->save();

        return $new;
    }

    /** Ask Razorpay about these payments' transfers. One failing never stops the rest. */
    private function check(iterable $payments): int
    {
        $n = 0;
        foreach ($payments as $payment) {
            $payment->refresh(); // an earlier one's settlement may have covered it
            if ($payment->settlement_status === 'settled' || ! filled($payment->transfer_id)) {
                continue;
            }
            try {
                $this->applyTransfer($payment, $this->razorpay->fetchTransfer((string) $payment->transfer_id));
                $n++;
            } catch (Throwable $e) {
                $payment->forceFill(['transfer_checked_at' => now()])->save();
                Log::warning('Route transfer check failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /**
     * Catch up with Razorpay where a webhook never came: shops being checked,
     * transfers on their way to a bank, and sends that failed.
     *
     * @return array{accounts: int, transfers: int, retried: int}
     */
    public function sync(): array
    {
        $out = ['accounts' => 0, 'transfers' => 0, 'retried' => 0];
        if (! $this->razorpay->isConfigured()) {
            return $out;
        }
        BusinessPayoutAccount::with('business')->whereNotNull('product_id')->whereIn('status', ['requested', 'under_review', 'needs_clarification'])
            ->orderBy('id')->limit(100)->get()
            ->each(function (BusinessPayoutAccount $acc) use (&$out): void {
                if ($acc->business !== null) {
                    $this->refresh($acc->business);
                    $out['accounts']++;
                }
            });

        $out['transfers'] = $this->check(Payment::whereNotNull('transfer_id')->where('status', PaymentStatus::Captured)
            ->whereIn('transfer_status', ['pending', 'processed'])->whereNull('settlement_status')->where('transfer_on_hold', false)
            ->where(fn ($q) => $q->whereNull('transfer_checked_at')->orWhere('transfer_checked_at', '<', now()->subMinutes(30)))
            ->orderBy('transfer_checked_at')->limit(100)->get());

        Payment::where('transfer_status', 'failed')->whereNull('transfer_id')->where('status', PaymentStatus::Captured)
            ->where('updated_at', '<', now()->subHour())->where('created_at', '>', now()->subDays(7))->orderBy('id')->limit(50)->get()
            ->each(function (Payment $p) use (&$out): void {
                $out['retried'] += filled($this->transfer($p)->transfer_id) ? 1 : 0;
                $p->touch(); // the next try is an hour away, whatever happened
            });

        // What Razorpay charged on recent payments (Route or not), for the admin's costs.
        Payment::where('status', PaymentStatus::Captured)->whereNull('gateway_charge')->whereNotNull('gateway_payment_id')
            ->where('created_at', '>', now()->subDays(2))
            ->where(fn ($q) => $q->whereNotNull('order_id')->orWhereNotNull('cake_order_id')->orWhereNotNull('table_booking_id'))
            ->latest('id')->limit(30)->get()
            ->each(function (Payment $p): void {
                if (($charge = $this->gatewayCharge($p)) !== null) {
                    $p->forceFill(['gateway_charge' => $charge])->save();
                }
            });

        return $out;
    }

    /* ------------------------------------------------------------ */
    /* Webhook */
    /* ------------------------------------------------------------ */

    /**
     * Route's own events: transfers going out or failing, a settlement reaching
     * a shop's bank, and a shop's account being checked. Everything else is 'not_ours'.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(array $payload): string
    {
        $event = (string) ($payload['event'] ?? '');

        if (in_array($event, ['transfer.processed', 'transfer.failed'], true)) {
            $entity = (array) ($payload['payload']['transfer']['entity'] ?? []);
            $payment = filled($entity['id'] ?? null) ? Payment::where('transfer_id', (string) $entity['id'])->first() : null;
            if ($payment !== null) {
                $this->applyTransfer($payment, ['status' => $event === 'transfer.failed' ? 'failed' : 'processed'] + $entity);
            }

            return 'route_transfer';
        }

        if ($event === 'settlement.processed') {
            $entity = (array) ($payload['payload']['settlement']['entity'] ?? []);
            $id = (string) ($entity['id'] ?? '');
            // Listee's own settlements come here too; no shop's payment is in those.
            $found = $id !== '' ? $this->settle($id, filled($entity['utr'] ?? null) ? (string) $entity['utr'] : null) : 0;
            $shop = $found === 0 ? BusinessPayoutAccount::where('account_id', (string) ($payload['account_id'] ?? ''))->value('business_id') : null;
            if ($shop !== null) {
                $this->check(Payment::where('business_id', $shop)->whereNotNull('transfer_id')->where('status', PaymentStatus::Captured)
                    ->whereNull('settlement_status')->where('transfer_on_hold', false)->orderBy('id')->limit(50)->get());
            }

            return 'route_settlement';
        }

        if (str_starts_with($event, 'product.route.')) {
            $entity = (array) ($payload['payload']['merchant_product']['entity'] ?? []);
            $acc = filled($entity['id'] ?? null) ? BusinessPayoutAccount::where('product_id', (string) $entity['id'])->first() : null;
            $acc ??= filled($payload['account_id'] ?? null) ? BusinessPayoutAccount::where('account_id', (string) $payload['account_id'])->first() : null;
            if ($acc !== null) {
                $status = (string) ($entity['activation_status'] ?? substr($event, strlen('product.route.')));
                if (in_array($status, self::STATUSES, true)) {
                    $this->setStatus($acc, $status, (array) ($payload['payload']['merchant_product']['data']['requirements'] ?? []));
                }
            }

            return 'route_account';
        }

        return 'not_ours';
    }

    /* ------------------------------------------------------------ */
    /* Admin */
    /* ------------------------------------------------------------ */

    /** The shop's money in a payment, less what was refunded. */
    private function shopNet(Payment $p): float
    {
        return max(0.0, (float) $p->transfer_amount - (float) $p->refunded_amount);
    }

    /** @return array<string, mixed> */
    public function adminState(): array
    {
        $accounts = BusinessPayoutAccount::with('business:id,name,slug')->latest('updated_at')->limit(200)->get();
        $transfers = Payment::with('business:id,name')->whereNotNull('transfer_status')->latest('id')->limit(100)->get();
        $costs = ['gateway' => 0.0, 'settlement' => 0.0, 'listee' => 0.0];
        foreach (Payment::where('status', PaymentStatus::Captured)->where('transfer_status', 'processed')->lazyById(500) as $p) {
            $c = $this->costs->of($p, $this->shopNet($p));
            foreach ($costs as $k => $v) {
                $costs[$k] = round($v + $c[$k], 2);
            }
        }
        $sum = fn (array $statuses) => (float) Payment::whereIn('transfer_status', $statuses)->sum('transfer_amount');

        return [
            'settings' => $this->settings->all(),
            'razorpayConfigured' => $this->razorpay->isConfigured(),
            'webhookEvents' => ['transfer.processed', 'transfer.failed', 'settlement.processed', 'product.route.under_review', 'product.route.needs_clarification', 'product.route.activated'],
            'totals' => [
                'sent' => $sum(['processed']),
                'onHold' => (float) Payment::where('transfer_on_hold', true)->whereIn('transfer_status', ['pending', 'processed'])->sum('transfer_amount'),
                'waiting' => $sum(['waiting', 'failed']),
                'inBank' => (float) Payment::whereNotNull('transfer_id')->where('settlement_status', 'settled')->sum('transfer_amount'),
                // The fee taken, and what it went on: Razorpay's two charges, the rest Listee's.
                'kept' => round((float) Payment::where('status', PaymentStatus::Captured)->where('transfer_status', 'processed')->sum(DB::raw('amount - transfer_amount')), 2),
                'charges' => $costs['gateway'],
                'settlementCharges' => $costs['settlement'],
                'listee' => $costs['listee'],
                'activeShops' => $accounts->where('status', 'activated')->count(),
            ],
            'accounts' => $accounts->map(fn (BusinessPayoutAccount $a) => [
                'business' => ['id' => $a->business_id, 'name' => $a->business?->name, 'slug' => $a->business?->slug],
            ] + $this->presentAccount($a))->values(),
            'transfers' => $transfers->map(fn (Payment $p) => [
                'id' => $p->uuid,
                'business' => $p->business?->name,
                'purpose' => $p->purpose ?? 'customer_order',
                'amount' => (float) $p->amount,
                'shopShare' => $p->transfer_amount !== null ? (float) $p->transfer_amount : null,
                'status' => $p->transfer_status,
                'onHold' => (bool) $p->transfer_on_hold,
                'error' => $p->transfer_error,
                'costs' => $p->transfer_amount !== null ? $this->costs->of($p, $this->shopNet($p)) : null,
                'payout' => $p->payout(),
                'paymentStatus' => $p->status?->value,
                'createdAt' => $p->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
