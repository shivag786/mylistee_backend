<?php

namespace App\Services\Payouts;

use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\BusinessPayoutAccount;
use App\Models\Payment;
use App\Services\RazorpayService;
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
 */
class RouteService
{
    /** Statuses Razorpay reports for the Route product. */
    private const STATUSES = ['requested', 'needs_clarification', 'under_review', 'activated', 'suspended'];

    public function __construct(
        private readonly RazorpayService $razorpay,
        private readonly RouteSettings $settings,
    ) {}

    public function on(): bool
    {
        return $this->settings->enabled() && $this->razorpay->isConfigured();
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

    /** Listee's share kept from an amount; the rest goes to the shop. */
    public function shopShare(float $amount): float
    {
        return round(max(0, $amount) * (100 - $this->settings->keepPercent()) / 100, 2);
    }

    /* ------------------------------------------------------------ */
    /* The shop's bank account */
    /* ------------------------------------------------------------ */

    /** @return array<string, mixed> */
    public function state(Business $business): array
    {
        $acc = $this->account($business);

        return [
            'routeOn' => $this->on(),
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
     * bank. Later: only the bank account can change. Each step is saved as it
     * succeeds, so a retry picks up where a failure stopped.
     *
     * @param  array<string, mixed>  $data  validated
     *
     * @throws ValidationException
     */
    public function submit(Business $business, array $data): BusinessPayoutAccount
    {
        if (! $this->on()) {
            throw ValidationException::withMessages(['account' => ['Direct bank payouts are not open yet. Please try again later.']]);
        }

        $acc = $this->account($business) ?? new BusinessPayoutAccount(['business_id' => $business->id]);
        if (! filled($acc->account_id)) {
            $pan = strtoupper(trim((string) ($data['pan'] ?? '')));
            $acc->fill([
                'legal_name' => trim((string) $data['legalName']),
                'business_type' => (string) $data['businessType'],
                'subcategory' => (string) ($data['subcategory'] ?? 'restaurant'),
                'contact_name' => trim((string) $data['contactName']),
                'email' => strtolower(trim((string) $data['email'])),
                'phone' => $this->digits((string) $data['phone']),
                'street' => trim((string) $data['street']),
                'city' => trim((string) $data['city']),
                'state' => strtoupper(trim((string) $data['state'])),
                'postal_code' => (string) $data['postalCode'],
                'pan_last4' => $pan !== '' ? substr($pan, -4) : null,
            ]);
        }
        $acc->forceFill(['status' => $acc->status ?: 'draft', 'error' => null])->save();

        try {
            if (! filled($acc->account_id)) {
                $res = $this->razorpay->createLinkedAccount($this->accountPayload($business, $acc, $data));
                $acc->forceFill(['account_id' => (string) $res['id']])->save();
            }
            if (! filled($acc->stakeholder_id)) {
                $res = $this->razorpay->createStakeholder($acc->account_id, $this->stakeholderPayload($acc, $data));
                $acc->forceFill(['stakeholder_id' => (string) ($res['id'] ?? '')])->save();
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
        $wasActive = $acc->active();
        $acc->forceFill([
            'status' => $status,
            'requirements' => array_values(array_map(fn ($r) => array_filter([
                'field' => (string) ($r['field_reference'] ?? ''),
                'reason' => (string) ($r['reason_code'] ?? ''),
                'description' => isset($r['description']) ? (string) $r['description'] : null,
                'url' => isset($r['resolution_url']) ? (string) $r['resolution_url'] : null,
            ], fn ($v) => $v !== null && $v !== ''), array_filter($requirements, 'is_array'))) ?: null,
            'activated_at' => $status === 'activated' ? ($acc->activated_at ?? now()) : $acc->activated_at,
            'error' => $status === 'activated' ? null : $acc->error,
        ])->save();

        if (! $wasActive && $acc->active()) {
            // Money that came in while the account was being checked.
            $this->sendWaiting($acc->business);
        }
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

        return array_filter([
            'email' => $acc->email,
            'phone' => $acc->phone,
            'type' => 'route',
            'reference_id' => 'shop_'.$business->id,
            'legal_business_name' => $acc->legal_name,
            'customer_facing_business_name' => mb_substr((string) $business->name, 0, 200),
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
        // A cake payment already worked out the shop's part (less the Listee Pay fee).
        $share = $share !== null ? max(0, round($share, 2)) : $this->shopShare($base);
        DB::afterCommit(function () use ($id, $share, $hold): void {
            $payment = Payment::find($id);
            if ($payment !== null && $payment->transfer_status === null) {
                $payment->forceFill(['transfer_amount' => $share, 'transfer_on_hold' => $hold])->save();
                $this->transfer($payment);
            }
        });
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
            $res = $this->razorpay->transferPayment((string) $payment->gateway_payment_id, [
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
            $payment->forceFill(['transfer_on_hold' => false, 'transfer_error' => null])->save();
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
    /* Webhook */
    /* ------------------------------------------------------------ */

    /**
     * Route's own events: transfers settling or failing, and a shop's account
     * being checked. Everything else is 'not_ours'.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(array $payload): string
    {
        $event = (string) ($payload['event'] ?? '');

        if (in_array($event, ['transfer.processed', 'transfer.failed'], true)) {
            $entity = (array) ($payload['payload']['transfer']['entity'] ?? []);
            $payment = filled($entity['id'] ?? null) ? Payment::where('transfer_id', (string) $entity['id'])->first() : null;
            if ($payment !== null && $payment->transfer_status !== 'reversed') {
                $failed = $event === 'transfer.failed';
                $payment->forceFill([
                    'transfer_status' => $failed ? 'failed' : 'processed',
                    'transfer_error' => $failed ? Str::limit((string) ($entity['error']['description'] ?? 'Transfer failed'), 280, '') : null,
                ])->save();
            }

            return 'route_transfer';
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

    /** @return array<string, mixed> */
    public function adminState(): array
    {
        $accounts = BusinessPayoutAccount::with('business:id,name,slug')->latest('updated_at')->limit(200)->get();
        $transfers = Payment::with('business:id,name')->whereNotNull('transfer_status')->latest('id')->limit(100)->get();
        $sum = fn (array $statuses) => (float) Payment::whereIn('transfer_status', $statuses)->sum('transfer_amount');

        return [
            'settings' => $this->settings->all(),
            'razorpayConfigured' => $this->razorpay->isConfigured(),
            'webhookEvents' => ['transfer.processed', 'transfer.failed', 'product.route.under_review', 'product.route.needs_clarification', 'product.route.activated'],
            'totals' => [
                'sent' => $sum(['processed']),
                'onHold' => (float) Payment::where('transfer_on_hold', true)->whereIn('transfer_status', ['pending', 'processed'])->sum('transfer_amount'),
                'waiting' => $sum(['waiting', 'failed']),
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
                'paymentStatus' => $p->status?->value,
                'createdAt' => $p->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
