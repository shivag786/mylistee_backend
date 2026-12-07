<?php

namespace App\Services;

use App\Models\Business;
use App\Models\CashMovement;
use App\Models\KhataEntry;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A shop's khata (udhaar book). A bill, or part of one, put on khata adds a
 * `credit` line for the customer's mobile; money they bring back adds a
 * `payment` line. Cash paid back goes into today's cash drawer, so the day
 * close still adds up.
 */
class KhataService
{
    public function __construct(private readonly DayReportService $reports) {}

    /** A 10-digit Indian mobile, or null. */
    public static function phone(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    /**
     * Put [amount] of a paid order on the customer's khata.
     *
     * @throws ValidationException when the order has no customer mobile
     */
    public function creditOrder(Order $order, float $amount, User $actor): KhataEntry
    {
        $order->loadMissing('customer:id,name,phone');
        $phone = self::phone($order->delivery_phone) ?? self::phone($order->customer?->phone);
        if ($phone === null) {
            throw ValidationException::withMessages(['customerPhone' => ['Khata needs the customer\'s mobile number.']]);
        }

        return KhataEntry::create([
            'business_id' => $order->business_id,
            'phone' => $phone,
            'name' => $order->customer_label ?? $order->customer?->name,
            'type' => KhataEntry::CREDIT,
            'amount' => round($amount, 2),
            'order_id' => $order->id,
            'note' => 'Bill '.($order->invoice_no ?? '#'.$order->token),
            'created_by' => $actor->id,
        ]);
    }

    /**
     * A line added by hand: money paid back (`payment`, with how), or old
     * udhaar written in (`credit`).
     *
     * @throws ValidationException
     */
    public function add(Business $business, string $phone, string $type, float $amount, ?string $method, ?string $name, ?string $note, User $actor): KhataEntry
    {
        $phone = self::phone($phone) ?? throw ValidationException::withMessages(['phone' => ['Enter a valid 10-digit mobile number.']]);
        $amount = round($amount, 2);
        if ($type === KhataEntry::PAYMENT && $amount > $this->balance($business, $phone) + 0.001) {
            throw ValidationException::withMessages(['amount' => ['That is more than this customer owes.']]);
        }
        $name = $name !== null && trim($name) !== '' ? trim($name) : $this->nameFor($business, $phone);

        return DB::transaction(function () use ($business, $phone, $type, $amount, $method, $name, $note, $actor): KhataEntry {
            $movement = null;
            if ($type === KhataEntry::PAYMENT && ($method ?? 'cod') === 'cod') {
                $movement = $this->reports->addMovement($business, 'in', $amount, 'Khata paid: '.($name ?? $phone), $actor);
            }

            return KhataEntry::create([
                'business_id' => $business->id,
                'phone' => $phone,
                'name' => $name,
                'type' => $type,
                'amount' => $amount,
                'method' => $type === KhataEntry::PAYMENT ? ($method ?? 'cod') : null,
                'cash_movement_id' => $movement?->id,
                'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 160) : null,
                'created_by' => $actor->id,
            ]);
        });
    }

    /**
     * Take back a line added by hand (a bill's khata line stays with the bill).
     *
     * @throws ValidationException
     */
    public function remove(KhataEntry $entry): void
    {
        if ($entry->order_id !== null) {
            throw ValidationException::withMessages(['entry' => ['This line came from a bill and stays with it.']]);
        }
        DB::transaction(function () use ($entry): void {
            if ($entry->cash_movement_id !== null) {
                CashMovement::whereKey($entry->cash_movement_id)->delete();
            }
            $entry->delete();
        });
    }

    public function balance(Business $business, string $phone): float
    {
        $row = KhataEntry::where('business_id', $business->id)->where('phone', $phone)
            ->selectRaw("SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END) as balance")
            ->first();

        return round((float) ($row->balance ?? 0), 2);
    }

    /**
     * Every customer in the book with what they owe, most owed first.
     *
     * @return array{customers: list<array<string, mixed>>, totalDue: float}
     */
    public function customers(Business $business, ?string $search = null): array
    {
        // A search picks people; their balance still counts every line.
        $phones = null;
        if ($search !== null && trim($search) !== '') {
            $s = trim($search);
            $phones = KhataEntry::where('business_id', $business->id)
                ->where(fn ($w) => $w->where('phone', 'like', "%{$s}%")->orWhere('name', 'like', "%{$s}%"))
                ->distinct()->pluck('phone');
        }
        $rows = KhataEntry::where('business_id', $business->id)
            ->when($phones !== null, fn ($q) => $q->whereIn('phone', $phones))
            ->groupBy('phone')
            ->selectRaw("phone, SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END) as balance")
            ->selectRaw("SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as given")
            ->selectRaw('MAX(created_at) as last_at, COUNT(*) as entries')
            ->get();

        $names = KhataEntry::where('business_id', $business->id)->whereIn('phone', $rows->pluck('phone'))
            ->whereNotNull('name')->latest('id')->get(['phone', 'name'])->unique('phone')->pluck('name', 'phone');

        $list = $rows->map(fn ($r) => [
            'phone' => $r->phone,
            'name' => $names[$r->phone] ?? null,
            'balance' => round((float) $r->balance, 2),
            'given' => round((float) $r->given, 2),
            'entries' => (int) $r->entries,
            'lastAt' => $r->last_at ? \Illuminate\Support\Carbon::parse($r->last_at)->toIso8601String() : null,
        ])->sortByDesc(fn ($c) => [$c['balance'] > 0 ? 1 : 0, $c['balance'], $c['lastAt']])->values();

        return [
            'customers' => $list->all(),
            'totalDue' => round((float) $list->sum(fn ($c) => max(0, $c['balance'])), 2),
        ];
    }

    /** @return array<string, mixed> */
    public function ledger(Business $business, string $phone): array
    {
        $phone = self::phone($phone) ?? '';
        $entries = KhataEntry::where('business_id', $business->id)->where('phone', $phone)
            ->with(['order:id,uuid,token,invoice_no,total', 'creator:id,name'])
            ->orderByDesc('id')->limit(300)->get();

        return [
            'phone' => $phone,
            'name' => $entries->firstWhere('name', '!=', null)?->name,
            'balance' => $this->balance($business, $phone),
            'entries' => $entries->map(fn (KhataEntry $e) => $this->payload($e))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function payload(KhataEntry $e): array
    {
        return [
            'id' => $e->uuid,
            'type' => $e->type,
            'amount' => (float) $e->amount,
            'method' => $e->method,
            'note' => $e->note,
            'order' => $e->order ? ['id' => $e->order->uuid, 'token' => $e->order->token, 'invoiceNo' => $e->order->invoice_no] : null,
            'by' => $e->creator?->name,
            'at' => $e->created_at?->toIso8601String(),
            'removable' => $e->order_id === null,
        ];
    }

    private function nameFor(Business $business, string $phone): ?string
    {
        return KhataEntry::where('business_id', $business->id)->where('phone', $phone)->whereNotNull('name')->latest('id')->value('name');
    }
}
