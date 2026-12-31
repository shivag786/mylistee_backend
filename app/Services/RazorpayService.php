<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thin REST client for the Razorpay API.
 *
 * Deliberately no SDK: Razorpay's Orders/Payments/Refunds endpoints are plain
 * Basic-auth JSON and the signature scheme is one hash_hmac call, so a package
 * would add a dependency (and its transitive curl/openssl pins) for no gain.
 * Everything here is protocol-level — business rules live in
 * {@see SubscriptionPaymentService}.
 *
 * Money is passed to Razorpay in the *smallest currency unit* (paise for INR).
 * Convert once, at the edge, with {@see self::toPaise()} — never multiply by 100
 * ad hoc, or a ₹499.99 plan silently becomes the wrong charge.
 */
class RazorpayService
{
    /** Razorpay rejects a receipt longer than this. */
    private const RECEIPT_MAX = 40;

    public function __construct(private readonly SettingService $settings) {}

    /** Is the gateway usable? Both keys must be present. */
    public function isConfigured(): bool
    {
        return filled($this->keyId()) && filled($this->keySecret());
    }

    /** The publishable key the browser needs to open Checkout. Never the secret. */
    public function publicKey(): ?string
    {
        return $this->keyId() ?: null;
    }

    /**
     * Convenience fee on an online payment, as a percentage. Admin-set; added to
     * the customer's bill, never taken out of the shop's price.
     */
    public function feePercent(): float
    {
        return max(0.0, (float) $this->settings->get('razorpayFeePercent', 2.0));
    }

    /*
     * Keys come from the admin panel first and the server's .env second, key by
     * key. The admin panel is what lets the gateway be connected or its keys
     * rotated without a deploy; .env keeps every existing install working until
     * someone fills the panel in. Each key falls back on its own, so saving only
     * a new webhook secret cannot orphan the API keys that were in .env.
     */

    private function keyId(): string
    {
        return (string) ($this->settings->get('razorpayKeyId') ?: config('razorpay.key_id'));
    }

    private function keySecret(): string
    {
        return (string) ($this->settings->get('razorpayKeySecret') ?: config('razorpay.key_secret'));
    }

    private function webhookSecret(): string
    {
        return (string) ($this->settings->get('razorpayWebhookSecret') ?: config('razorpay.webhook_secret'));
    }

    /** Rupees → paise, rounded once so float drift can never reach the gateway. */
    public function toPaise(float|string $rupees): int
    {
        return (int) round(((float) $rupees) * 100);
    }

    public function toRupees(int $paise): float
    {
        return round($paise / 100, 2);
    }

    /**
     * Create a Razorpay order — the object Checkout is opened against.
     *
     * @param  array<string, string>  $notes  Echoed back on the payment + webhook;
     *                                        used to trace a payment to a business/plan.
     * @return array<string, mixed> The raw Razorpay order.
     */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): array
    {
        if ($amountPaise < 100) {
            // Razorpay's floor for INR is ₹1.00. A free plan must never get here.
            throw new RuntimeException('Razorpay orders must be at least 1.00 in the given currency.');
        }

        return $this->request('post', 'orders', [
            'amount' => $amountPaise,
            'currency' => strtoupper($currency),
            'receipt' => substr($receipt, 0, self::RECEIPT_MAX),
            'payment_capture' => config('razorpay.auto_capture') ? 1 : 0,
            'notes' => $notes,
        ]);
    }

    /** @return array<string, mixed> */
    public function fetchOrder(string $orderId): array
    {
        return $this->request('get', "orders/{$orderId}");
    }

    /** @return array<string, mixed> */
    public function fetchPayment(string $paymentId): array
    {
        return $this->request('get', "payments/{$paymentId}");
    }

    /**
     * Create a Razorpay Payment Link — a hosted page anyone can pay from (shared
     * on WhatsApp, SMS or email), no Checkout or sign-in needed.
     *
     * @param  array<string, mixed>  $payload  amount (paise), description, customer, notify, notes, …
     * @return array<string, mixed> The raw link: id (plink_…), short_url, status.
     */
    public function createPaymentLink(array $payload): array
    {
        return $this->request('post', 'payment_links', $payload + ['currency' => 'INR', 'accept_partial' => false]);
    }

    /** @return array<string, mixed>  Includes status (created|paid|cancelled|expired) and payments. */
    public function fetchPaymentLink(string $linkId): array
    {
        return $this->request('get', "payment_links/{$linkId}");
    }

    /** @return array<string, mixed> */
    public function cancelPaymentLink(string $linkId): array
    {
        return $this->request('post', "payment_links/{$linkId}/cancel");
    }

    /**
     * Refund a captured payment. A null amount refunds the full remaining balance.
     *
     * @param  array<string, string>  $notes
     * @return array<string, mixed> The raw Razorpay refund.
     */
    public function refund(string $paymentId, ?int $amountPaise = null, array $notes = [], bool $reverseTransfers = false): array
    {
        $payload = ['speed' => 'normal', 'notes' => $notes];
        if ($amountPaise !== null) {
            $payload['amount'] = $amountPaise;
        }
        if ($reverseTransfers) {
            // Route: take the shop's share back from its linked account first.
            $payload['reverse_all'] = true;
        }

        return $this->request('post', "payments/{$paymentId}/refund", $payload);
    }

    /*
     * Route — a linked account per shop, so its share of a customer's payment
     * goes straight to the shop's bank. Accounts and their product settings
     * live on the v2 API; transfers on v1.
     */

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> Includes id (acc_…) and status.
     */
    public function createLinkedAccount(array $payload): array
    {
        return $this->request('post', 'accounts', $payload, 'v2');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> Includes id (sth_…).
     */
    public function createStakeholder(string $accountId, array $payload): array
    {
        return $this->request('post', "accounts/{$accountId}/stakeholders", $payload, 'v2');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateLinkedAccount(string $accountId, array $payload): array
    {
        return $this->request('patch', "accounts/{$accountId}", $payload, 'v2');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateStakeholder(string $accountId, string $stakeholderId, array $payload): array
    {
        return $this->request('patch', "accounts/{$accountId}/stakeholders/{$stakeholderId}", $payload, 'v2');
    }

    /** @return array<string, mixed>  Includes id (acc_prd_…), activation_status and requirements. */
    public function requestRouteProduct(string $accountId): array
    {
        return $this->request('post', "accounts/{$accountId}/products", ['product_name' => 'route', 'tnc_accepted' => true], 'v2');
    }

    /**
     * @param  array<string, mixed>  $payload  settlements {account_number, ifsc_code, beneficiary_name}
     * @return array<string, mixed>
     */
    public function updateRouteProduct(string $accountId, string $productId, array $payload): array
    {
        return $this->request('patch', "accounts/{$accountId}/products/{$productId}", $payload + ['tnc_accepted' => true], 'v2');
    }

    /** @return array<string, mixed> */
    public function fetchRouteProduct(string $accountId, string $productId): array
    {
        return $this->request('get', "accounts/{$accountId}/products/{$productId}", [], 'v2');
    }

    /**
     * Send part of a captured payment to a linked account.
     *
     * @param  array<string, mixed>  $transfer  account, amount (paise), currency, notes, on_hold
     * @return array<string, mixed> The transfer (trf_…).
     */
    public function transferPayment(string $paymentId, array $transfer): array
    {
        $result = $this->request('post', "payments/{$paymentId}/transfers", ['transfers' => [$transfer]]);

        return (array) ($result['items'][0] ?? $result);
    }

    /** @return array<string, mixed>  status, settlement_status and recipient_settlement_id (setl_…). */
    public function fetchTransfer(string $transferId): array
    {
        return $this->request('get', "transfers/{$transferId}");
    }

    /** @return list<array<string, mixed>> */
    public function paymentTransfers(string $paymentId): array
    {
        return array_values((array) ($this->request('get', "payments/{$paymentId}/transfers")['items'] ?? []));
    }

    /**
     * Every transfer that went to a shop's bank in one settlement, each with
     * its settlement (status, UTR).
     *
     * @return list<array<string, mixed>>
     */
    public function settlementTransfers(string $settlementId): array
    {
        $all = [];
        do {
            $items = array_values((array) ($this->request('get', 'transfers', [
                'recipient_settlement_id' => $settlementId, 'expand[]' => 'recipient_settlement', 'count' => 100, 'skip' => count($all),
            ])['items'] ?? []));
            $all = array_merge($all, $items);
        } while (count($items) === 100 && count($all) < 2000);

        return $all;
    }

    /**
     * Hold a transfer's settlement to the shop, or let it go.
     *
     * @return array<string, mixed>
     */
    public function setTransferHold(string $transferId, bool $hold): array
    {
        return $this->request('patch', "transfers/{$transferId}", ['on_hold' => $hold]);
    }

    /**
     * Verify the handshake Checkout hands back to the browser.
     *
     * Razorpay signs `order_id|payment_id` with the key secret. Because the
     * browser is an untrusted courier, a payment is NEVER trusted without this —
     * anyone can POST a made-up payment id at the verify endpoint.
     */
    public function verifyPaymentSignature(string $orderId, string $paymentId, string $signature): bool
    {
        return $this->signatureMatches("{$orderId}|{$paymentId}", $signature, $this->keySecret());
    }

    /**
     * Verify a webhook against the *raw* request body.
     *
     * Must be the untouched bytes — re-encoding a decoded array reorders keys and
     * breaks the HMAC. Signed with the webhook secret, which is a different
     * secret from the API key.
     */
    public function verifyWebhookSignature(string $rawBody, string $signature): bool
    {
        $secret = $this->webhookSecret();

        if ($secret === '') {
            // Fail closed: an unverifiable webhook is an untrusted webhook.
            Log::warning('Razorpay webhook rejected: no webhook secret is set (admin panel or RAZORPAY_WEBHOOK_SECRET).');

            return false;
        }

        return $this->signatureMatches($rawBody, $signature, $secret);
    }

    private function signatureMatches(string $payload, string $signature, string $secret): bool
    {
        if ($secret === '' || $signature === '') {
            return false;
        }

        // hash_equals, not ===, so a wrong signature can't be recovered byte by
        // byte from response timing.
        return hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload = [], string $version = 'v1'): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Razorpay is not configured. Add the keys in Admin > Settings, or set RAZORPAY_KEY_ID and RAZORPAY_KEY_SECRET.');
        }

        $base = rtrim((string) config('razorpay.base_url'), '/');
        if ($version !== 'v1') {
            $base = preg_replace('#/v1$#', '/'.$version, $base) ?? $base;
        }
        $url = "{$base}/{$path}";

        $response = $this->client()->{$method}($url, $payload);

        if ($response->failed()) {
            $error = $response->json('error', []);
            $description = $error['description'] ?? 'Razorpay request failed.';

            // The key secret is never in the payload, but ids and amounts are —
            // log them, they are what makes a failed charge traceable.
            Log::error('Razorpay API error', [
                'path' => $path,
                'status' => $response->status(),
                'code' => $error['code'] ?? null,
                'description' => $description,
            ]);

            throw new RuntimeException($description);
        }

        return (array) $response->json();
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth($this->keyId(), $this->keySecret())
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('razorpay.timeout', 30))
            ->retry(2, 200, throw: false);
    }
}
