<?php

namespace App\Services\WhatsApp;

use App\Models\User;
use App\Models\WhatsAppMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The admin's WhatsApp wallet: the money put into Meta for messages, what the
 * messages cost, and how many more messages that pays for.
 *
 * Meta has no API for a prepaid balance, so Listee keeps its own: the admin
 * records each top-up made at Meta, every message carries its cost (an
 * estimate when sent, then Meta's real billing from the webhook), and
 * balance = top-ups − costs. "Set balance" corrects it to Meta's own figure.
 */
class WhatsAppWalletService
{
    public function __construct(private readonly WhatsAppSettings $settings) {}

    public function balance(): float
    {
        $added = (float) DB::table('whatsapp_wallet_entries')->sum('amount');
        $spent = (float) WhatsAppMessage::query()->sum('cost');

        return round($added - $spent, 2);
    }

    /** One message of this category, GST included (₹). */
    public function price(string $category): float
    {
        $rate = (float) ($this->settings->rates()[strtolower($category)] ?? 0);

        return round($rate * (1 + $this->settings->gstPercent() / 100), 4);
    }

    /** How many more paid messages of this category the wallet pays for, above the minimum. */
    public function messagesLeft(string $category): int
    {
        $price = $this->price($category);
        $spendable = max(0, $this->balance() - $this->settings->minBalance());

        return $price > 0 ? (int) floor($spendable / $price) : PHP_INT_MAX;
    }

    /**
     * What a message is expected to cost before Meta says. A utility message
     * to someone who wrote to us in the last 24 hours is free.
     */
    public function estimate(string $category, bool $windowOpen): float
    {
        $category = strtolower($category);
        if ($windowOpen && $category === 'utility') {
            return 0.0;
        }

        return $this->price($category);
    }

    /**
     * Why a paid message may not go out now, or null when it may. Keeps the
     * balance above the admin's minimum and inside the daily limits.
     */
    public function blockedReason(float $cost, ?int $businessId, string $purpose): ?string
    {
        if ($cost <= 0) {
            return null;
        }
        if ($this->balance() - $cost < $this->settings->minBalance()) {
            return 'WhatsApp wallet is low. Add money at Meta and record it in admin → WhatsApp → Wallet.';
        }
        if (in_array($purpose, ['otp', 'test', WhatsAppBroadcastService::PURPOSE], true)) {
            return null; // a login code, or what the admin sends knowing its cost, is never held back by the daily limits
        }

        $today = $this->startOfToday();
        $limit = $this->settings->dailyLimit();
        if ($limit > 0 && $this->paidSince($today) >= $limit) {
            return "Today's WhatsApp limit ({$limit} paid messages) is reached.";
        }
        $shopLimit = $this->settings->shopDailyLimit();
        // The shop's own paid messages (bills, offers) aren't held to the free daily limit.
        if ($businessId !== null && $shopLimit > 0 && ! in_array($purpose, WhatsAppShopWalletService::SHOP_PAID, true) && $this->paidSince($today, $businessId) >= $shopLimit) {
            return "This shop's WhatsApp limit for today ({$shopLimit} paid messages) is reached.";
        }

        return null;
    }

    /** Record money added at Meta (or a correction with a sign). */
    public function add(float $amount, string $kind, ?string $note, ?User $by): void
    {
        DB::table('whatsapp_wallet_entries')->insert([
            'amount' => round($amount, 2),
            'kind' => $kind,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'created_by' => $by?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Make the balance read exactly what Meta's Billing shows. */
    public function setBalance(float $target, ?User $by): void
    {
        $diff = round($target - $this->balance(), 2);
        if ($diff != 0.0) {
            $this->add($diff, 'adjust', 'Set to match Meta: ₹'.number_format($target, 2), $by);
        }
    }

    /**
     * The wallet card on admin → WhatsApp.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $balance = $this->balance();
        $prices = [];
        $left = [];
        foreach (WhatsAppSettings::CATEGORIES as $category) {
            $price = $this->price($category);
            $prices[$category] = $price;
            $left[$category] = $price > 0 ? $this->messagesLeft($category) : null;
        }

        $monthStart = now(config('app.business_timezone'))->startOfMonth()->utc();
        $month = WhatsAppMessage::query()
            ->where('created_at', '>=', $monthStart)
            ->whereIn('status', ['sent', 'delivered', 'read'])
            ->selectRaw('COALESCE(category, ?) as cat, COUNT(*) as n, SUM(cost) as spent, SUM(CASE WHEN cost > 0 THEN 1 ELSE 0 END) as paid', ['unknown'])
            ->groupBy('cat')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->cat => ['messages' => (int) $r->n, 'paid' => (int) $r->paid, 'spent' => round((float) $r->spent, 2)]]);

        $today = $this->startOfToday();

        return [
            'balance' => $balance,
            'low' => $balance < $this->settings->lowBalanceAlert(),
            'stopped' => $balance <= $this->settings->minBalance(),
            'prices' => $prices,
            'messagesLeft' => $left,
            'month' => [
                'spent' => round((float) $month->sum('spent'), 2),
                'messages' => (int) $month->sum('messages'),
                'free' => (int) ($month->sum('messages') - $month->sum('paid')),
                'byCategory' => $month->all(),
            ],
            'today' => [
                'paid' => $this->paidSince($today),
                'limit' => $this->settings->dailyLimit(),
            ],
            'entries' => DB::table('whatsapp_wallet_entries')
                ->leftJoin('users', 'users.id', '=', 'whatsapp_wallet_entries.created_by')
                ->orderByDesc('whatsapp_wallet_entries.id')
                ->limit(10)
                ->get(['whatsapp_wallet_entries.amount', 'whatsapp_wallet_entries.kind', 'whatsapp_wallet_entries.note', 'whatsapp_wallet_entries.created_at', 'users.name as by'])
                ->map(fn ($e) => [
                    'amount' => (float) $e->amount,
                    'kind' => $e->kind,
                    'note' => $e->note,
                    'by' => $e->by,
                    'at' => $e->created_at ? Carbon::parse($e->created_at)->toIso8601String() : null,
                ])->all(),
        ];
    }

    /**
     * Paid messages (cost > 0) sent since a moment, for everyone or one shop.
     * The admin's greetings don't count, or one would use up the day's limit
     * and hold back order updates.
     */
    public function paidSince(CarbonInterface $since, ?int $businessId = null): int
    {
        return WhatsAppMessage::query()
            ->where('created_at', '>=', $since)
            ->where('cost', '>', 0)
            ->where('status', '!=', 'failed')
            ->where('purpose', '!=', WhatsAppBroadcastService::PURPOSE)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->count();
    }

    private function startOfToday(): CarbonInterface
    {
        return now(config('app.business_timezone'))->startOfDay()->utc();
    }
}
