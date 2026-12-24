<?php

namespace App\Services\AiAdvisor;

use App\Enums\PromotionType;
use App\Events\AiCampaignApproved;
use App\Models\AiSuggestion;
use App\Models\Business;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\User;
use App\Services\AiAssistantService;
use App\Services\ComboService;
use App\Services\PlanAccessService;
use App\Services\PromotionService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * AI Sales Manager (kind `sales`: offers, combos, discounts) and AI Customer
 * Growth Advisor (kind `growth`: win-back, first order, loyalty, reviews…).
 *
 * generate(): last-30-day aggregates → Gemini → AiAdvisorGuard → saved as
 * pending suggestions (the previous pending ones of that kind expire).
 * A shop without enough orders gets a few "starter" ideas from its menu alone
 * (config ai_advisor.starter); more unlock with real sales.
 * approve(): turns one into real promotions / a combo / a coupon through the
 * existing services, and for growth fires AiCampaignApproved (push).
 */
class AiAdvisorService
{
    public function __construct(
        private readonly AiAssistantService $ai,
        private readonly AdvisorStatsService $stats,
        private readonly AiAdvisorGuard $guard,
        private readonly PromotionService $promotions,
        private readonly ComboService $combos,
        private readonly PlanAccessService $access,
    ) {}

    /** Needs the AI switched on with a Gemini key. */
    public function available(): bool
    {
        return $this->ai->enabled() && $this->ai->provider() === 'gemini';
    }

    /** Orders in the window before the AI works from real sales. */
    public function minOrders(): int
    {
        return max(1, (int) config('ai_advisor.starter.min_orders', 3));
    }

    /**
     * Where the shop stands on the way to sales-based ideas. `active` = too
     * few orders yet, so only starter ideas (from the menu) are given.
     *
     * @return array{active: bool, orders: int, ordersNeeded: int, windowDays: int, total: int, left: int}
     */
    public function starter(Business $business, string $kind): array
    {
        $orders = $this->stats->orderCount($business);
        $total = max(0, (int) config('ai_advisor.starter.total', 5));
        $active = $orders < $this->minOrders();
        // Growth ideas write to past customers; a new shop has none to write to.
        $left = $active && AiSuggestion::isSalesKind($kind)
            ? max(0, $total - AiSuggestion::query()->where('business_id', $business->id)->where('stats->starter', true)->count())
            : 0;

        return [
            'active' => $active,
            'orders' => $orders,
            'ordersNeeded' => $this->minOrders(),
            'windowDays' => max(7, (int) config('ai_advisor.window_days', 30)),
            'total' => $total,
            'left' => $left,
        ];
    }

    public function refreshesLeft(Business $business, string $kind): int
    {
        return max(0, (int) config('ai_advisor.manual_refresh_per_day', 3) - (int) $this->counter()->get($this->refreshKey($business, $kind), 0));
    }

    /** The owner's "Refresh suggestions": generate() behind the daily throttle. */
    public function refresh(Business $business, string $kind): array
    {
        if ($this->refreshesLeft($business, $kind) <= 0) {
            throw ValidationException::withMessages(['refresh' => ['You have refreshed these ideas enough for today. New ideas come every night on their own.']]);
        }
        $out = $this->generate($business, $kind, 'refresh');
        $this->counter()->put($this->refreshKey($business, $kind), (int) $this->counter()->get($this->refreshKey($business, $kind), 0) + 1, now()->endOfDay());

        return $out;
    }

    /**
     * Ask the AI for fresh ideas and save the safe ones.
     *
     * @return list<AiSuggestion>
     *
     * @throws ValidationException when there is too little data
     * @throws RuntimeException when the AI fails or returns nothing usable
     */
    public function generate(Business $business, string $kind, string $source = 'system'): array
    {
        $sales = AiSuggestion::isSalesKind($kind);
        $starter = $this->starter($business, $kind);
        $isStarter = $starter['active'];
        if ($isStarter && $starter['left'] === 0) {
            throw ValidationException::withMessages(['orders' => [$this->needSalesMessage($starter, $sales)]]);
        }
        $stats = $sales ? $this->stats->sales($business) : $this->stats->growth($business);
        $max = $isStarter
            ? min($this->ai->ideasPerAnswer(), $starter['left'], max(1, (int) config('ai_advisor.starter.per_ask', 3)))
            : $this->ai->ideasPerAnswer();

        $catalog = collect($sales ? $stats['catalog'] : $this->stats->catalog($business))->keyBy('id')->all();
        if ($isStarter && count($catalog) < 2) {
            throw ValidationException::withMessages(['menu' => ['Add at least 2 items with prices to your menu first. AI makes your first ideas from it.']]);
        }
        [$system, $prompt] = match (true) {
            $isStarter => $this->starterPrompt($business, $stats, $kind, $max),
            $sales => $this->salesPrompt($business, $stats, $kind),
            default => $this->growthPrompt($business, $stats, $catalog),
        };

        $content = $this->ai->askGemini($system, [['text' => $prompt]], temperature: 0.7, timeout: 90);
        $json = $this->ai->decodeJson($content);
        $raw = $json['suggestions'] ?? (is_array($json) && array_is_list($json) ? $json : []);

        $clean = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $safe = $sales ? $this->guard->sales($row, $catalog) : $this->guard->growth($row);
            // A Grow tab asks for one sort only: drop what does not belong there.
            if ($safe !== null && $kind === AiSuggestion::KIND_COMBO && $safe['type'] !== 'combo') {
                $safe = null;
            }
            if ($safe !== null && $kind === AiSuggestion::KIND_OFFER && $safe['type'] === 'combo') {
                $safe = null;
            }
            if ($safe !== null) {
                if ($isStarter) {
                    $safe['expectedImpact'] = ''; // no sales yet, so any forecast is a guess
                }
                $clean[] = $safe;
            }
            if (count($clean) >= $max) {
                break;
            }
        }
        if ($clean === []) {
            Log::info('AI advisor returned nothing usable', ['business' => $business->id, 'kind' => $kind, 'content' => mb_substr($content, 0, 400)]);
            throw new RuntimeException('The AI could not come up with safe ideas this time. Please try again later.');
        }

        $this->ai->record($business, 'advisor_'.$kind, $source);
        unset($stats['catalog']);
        if ($isStarter) {
            $stats['starter'] = true;
        }
        $batch = (string) Str::uuid();

        return DB::transaction(function () use ($business, $kind, $clean, $stats, $batch, $isStarter): array {
            // Starter ideas are few, so a second ask adds to the first instead of replacing it.
            if (! $isStarter) {
                AiSuggestion::query()->where('business_id', $business->id)->where('kind', $kind)
                    ->where('status', 'pending')->update(['status' => 'expired']);
            }

            return array_map(fn (array $s) => AiSuggestion::create([
                'business_id' => $business->id,
                'kind' => $kind,
                'batch' => $batch,
                'type' => $s['type'],
                'title' => $s['title'],
                'message' => $s['message'] ?: null,
                'reasoning' => $s['reasoning'] ?: null,
                'payload' => array_diff_key($s, array_flip(['type', 'title', 'message', 'reasoning'])),
                'stats' => $stats,
                'status' => 'pending',
            ]), $clean);
        });
    }

    /**
     * Approve one suggestion. `$edits` may change the title, message, value,
     * minimum order, validity, time window or (growth) send time; the safety
     * rules run again on the result.
     *
     * @param  array<string, mixed>  $edits
     */
    public function approve(AiSuggestion $s, User $actor, array $edits = []): AiSuggestion
    {
        if ($s->status !== 'pending') {
            throw ValidationException::withMessages(['status' => ['This idea was already '.$s->status.'.']]);
        }
        $business = $s->business;

        return AiSuggestion::isSalesKind($s->kind)
            ? $this->approveSales($s, $business, $actor, $edits)
            : $this->approveGrowth($s, $business, $actor, $edits);
    }

    public function dismiss(AiSuggestion $s, User $actor): AiSuggestion
    {
        if ($s->status === 'pending') {
            $s->update(['status' => 'dismissed', 'decided_by' => $actor->id, 'decided_at' => now()]);
        }

        return $s;
    }

    // ------------------------------------------------------------- approve

    /** @param  array<string, mixed>  $edits */
    private function approveSales(AiSuggestion $s, Business $business, User $actor, array $edits): AiSuggestion
    {
        $catalog = collect($this->stats->catalog($business))->keyBy('id')->all();
        $merged = array_merge(
            ['type' => $s->type, 'title' => $s->title, 'message' => $s->message, 'reasoning' => $s->reasoning],
            $s->payload ?? [],
            array_intersect_key($edits, array_flip(['title', 'message', 'value', 'minOrder', 'validityDays', 'timeFrom', 'timeTo', 'days', 'productIds', 'quantities'])),
        );
        // The owner changed the price: words they did not rewrite must not keep the old one.
        $was = $s->payload['value'] ?? null;
        if (isset($edits['value']) && is_numeric($was) && (float) $was !== (float) $edits['value']) {
            foreach (['title', 'message'] as $text) {
                if (! isset($edits[$text]) || $edits[$text] === $s->{$text}) {
                    $merged[$text] = $this->guard->withNumber((string) $merged[$text], (float) $was, (float) $edits['value']);
                }
            }
        }
        $safe = $this->guard->sales($merged, $catalog);
        if ($safe === null) {
            throw ValidationException::withMessages(['suggestion' => ['These items are no longer on your menu, so this idea cannot be used. Refresh for new ideas.']]);
        }

        $start = now();
        // The Grow page picks the last day (today = 24 h, tomorrow = 48 h, or a date).
        // or the exact hour ("endsAt": 2, 4 or 24 hours from now, or a picked time).
        $byHour = isset($edits['endsAt']);
        $end = match (true) {
            $byHour => Carbon::parse((string) $edits['endsAt'])->setTimezone(config('app.timezone')),
            isset($edits['until']) => Carbon::parse((string) $edits['until'], $this->tz())->endOfDay()->setTimezone(config('app.timezone')),
            default => now()->addDays($safe['validityDays'])->endOfDay(),
        };
        $till = $byHour ? $end->copy()->setTimezone($this->tz())->format('g:i A, j M') : $end->format('j M');
        $products = Product::query()->where('business_id', $business->id)->whereIn('id', $safe['productIds'])->get()->keyBy('id');

        $result = DB::transaction(function () use ($safe, $business, $actor, $start, $end, $till, $products): array {
            $type = $safe['type'];

            if ($type === 'combo') {
                $this->needModule($business, 'combos', 'Combos');
                $combo = $this->combos->create($business, [
                    'name' => $safe['title'],
                    'combo_price' => $safe['value'],
                    'starts_at' => $start,
                    'ends_at' => $end,
                ], $products->values()->map(fn (Product $p) => ['product_id' => $p->uuid, 'quantity' => (int) ($safe['quantities'][$p->id] ?? 1)])->all(), null, $actor);

                return ['combo' => $combo->uuid, 'summary' => "Combo “{$combo->name}” at ₹".$this->n($safe['value']).' is live till '.$till.'.'];
            }

            if (in_array($type, ['percent', 'flat'], true) && $safe['productIds'] === []) {
                $this->needModule($business, 'rewards', 'Coupons');
                $coupon = $this->coupon($business, $safe['title'], $type, $safe['value'], $safe['minOrder'], $end);

                return ['coupon' => $coupon->code, 'summary' => "Coupon {$coupon->code} is live till ".$till.'. Share it with your customers.'];
            }

            $this->needModule($business, 'grow_sales', 'Offers');
            $uuids = [];
            foreach ($products as $product) {
                $data = [
                    'promotion_type' => match ($type) {
                        'happy_hour' => PromotionType::HappyHour->value,
                        'bogo' => PromotionType::Bogo->value,
                        'flat' => PromotionType::Flat->value,
                        default => PromotionType::Percentage->value,
                    },
                    'name' => $safe['title'],
                    'discount_type' => $type === 'flat' ? 'flat' : 'percentage',
                    'value' => $type === 'bogo' ? null : $safe['value'],
                    'buy_qty' => $safe['buyQty'],
                    'get_qty' => $safe['getQty'],
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'daily_start_time' => $safe['timeFrom'],
                    'daily_end_time' => $safe['timeTo'],
                ];
                $promo = $this->promotions->create($business, $data, $actor, $product);
                if ($safe['days'] !== []) {
                    $promo->config = array_merge($promo->config ?? [], ['days' => $safe['days']]);
                    $promo->save();
                }
                $uuids[] = $promo->uuid;
            }

            return ['promotions' => $uuids, 'summary' => count($uuids).' '.(count($uuids) === 1 ? 'offer is' : 'offers are').' live on your menu till '.$till.'.'];
        });

        $s->update([
            'title' => $safe['title'],
            'message' => $safe['message'] ?: null,
            'payload' => array_diff_key($safe, array_flip(['type', 'title', 'message', 'reasoning'])),
            'status' => 'approved',
            'result' => $result,
            'decided_by' => $actor->id,
            'decided_at' => now(),
        ]);

        return $s->fresh();
    }

    /** @param  array<string, mixed>  $edits */
    private function approveGrowth(AiSuggestion $s, Business $business, User $actor, array $edits): AiSuggestion
    {
        $merged = array_merge(
            ['type' => $s->type, 'title' => $s->title, 'message' => $s->message, 'reasoning' => $s->reasoning],
            $s->payload ?? [],
            array_intersect_key($edits, array_flip(['title', 'pushTitle', 'message', 'segment', 'sendTime'])),
        );
        if (array_key_exists('offer', $edits)) {
            $merged['offer'] = $edits['offer']; // null removes the offer
        }
        $safe = $this->guard->growth($merged);
        if ($safe === null) {
            throw ValidationException::withMessages(['message' => ['Add a title and a message first.']]);
        }

        $result = DB::transaction(function () use ($safe, $business): array {
            $result = ['summary' => ''];
            if ($safe['offer'] !== null) {
                $this->needModule($business, 'rewards', 'Coupons');
                $end = now()->addDays($safe['offer']['validityDays'])->endOfDay();
                $coupon = $this->coupon($business, $safe['title'], $safe['offer']['kind'], $safe['offer']['value'], $safe['offer']['minOrder'], $end);
                $result['coupon'] = $coupon->code;
            }

            return $result;
        });

        // The push text carries the coupon code.
        $body = $safe['message'];
        if (isset($result['coupon'])) {
            $body = str_contains($body, '{CODE}') ? str_replace('{CODE}', $result['coupon'], $body) : rtrim($body).' Code: '.$result['coupon'];
        }
        $body = str_replace('{CODE}', '', $body);
        $sendAt = ($edits['sendNow'] ?? false) ? now() : $this->sendAt($safe['sendTime']);
        $result['summary'] = (isset($result['coupon']) ? "Coupon {$result['coupon']} created. " : '')
            .'The notification goes out '.($sendAt->lte(now()->addMinute()) ? 'now' : 'at '.$sendAt->copy()->setTimezone($this->tz())->format('g:i A, j M')).'.';

        $s->update([
            'title' => $safe['title'],
            'message' => $body,
            'payload' => array_diff_key($safe, array_flip(['type', 'title', 'message', 'reasoning'])),
            'status' => 'approved',
            'result' => $result,
            'send_at' => $sendAt,
            'decided_by' => $actor->id,
            'decided_at' => now(),
        ]);

        AiCampaignApproved::dispatch($s->fresh(), $actor);

        return $s->fresh();
    }

    /** Next time the push may go: the AI's best time (today or tomorrow), never in quiet hours (22:00–08:00). */
    private function sendAt(?string $time): Carbon
    {
        $now = now($this->tz());
        $at = $time !== null ? $now->copy()->setTimeFromTimeString($time) : $now->copy();
        if ($time !== null && $at->lt($now->copy()->subMinutes(5))) {
            $at->addDay();
        }
        if ($at->hour >= 22) {
            $at = $at->addDay()->setTime(8, 30);
        } elseif ($at->hour < 8) {
            $at->setTime(8, 30);
        }

        return $at->setTimezone(config('app.timezone'));
    }

    private function coupon(Business $business, string $title, string $kind, float $value, ?float $minOrder, Carbon $end): Coupon
    {
        do {
            $code = 'AI'.strtoupper(Str::random(5));
        } while (Coupon::query()->where('business_id', $business->id)->where('code', $code)->exists());

        return Coupon::create([
            'business_id' => $business->id,
            'kind' => Coupon::KIND_CODE,
            'code' => $code,
            'title' => mb_substr($title, 0, 80),
            'discount_type' => $kind === 'flat' ? 'flat' : 'percent',
            'value' => $value,
            'min_bill' => $minOrder,
            'per_customer_limit' => 1,
            'starts_at' => now(),
            'expires_at' => $end,
            'active' => true,
        ]);
    }

    private function needModule(Business $business, string $module, string $label): void
    {
        if (! $this->access->allows($business, $module)) {
            throw ValidationException::withMessages(['plan' => ["{$label} are not in your plan. Upgrade to use this idea."]]);
        }
    }

    // ------------------------------------------------------------- prompts

    /** @param  array{orders: int, ordersNeeded: int, total: int}  $starter */
    private function needSalesMessage(array $starter, bool $sales): string
    {
        $more = $starter['ordersNeeded'] - $starter['orders'];
        $bills = $more.' more '.($more === 1 ? 'bill' : 'bills');

        return $sales
            ? "Your {$starter['total']} starter ideas are used. AI can not see what sells in your shop yet. Make {$bills} on Listee to get more ideas."
            : "AI can not see your customers yet. Make {$bills} on Listee with the customer’s mobile number to get these ideas.";
    }

    /**
     * First ideas for a shop with no sales history: the menu and its prices only.
     *
     * @return array{0: string, 1: string}
     */
    private function starterPrompt(Business $business, array $stats, string $kind, int $n): array
    {
        $max = $this->guard->maxPercent();
        $ratio = (int) round((float) config('ai_advisor.rules.min_combo_price_ratio', 0.8) * 100);
        $catalog = implode("\n", array_map(fn ($p) => "{$p['id']} | {$p['name']} | ₹{$p['price']}".($p['category'] ? " | {$p['category']}" : ''), $stats['catalog']));

        $system = 'You are the sales manager of a small Indian shop that is new on Listee (local ordering + rewards app). '
            .'There is no sales history yet, so you work only from its menu and prices. Never claim or imply sales numbers, best sellers, busy or slow hours. '
            .'Reply with JSON only.';

        $prompt = "Shop: {$business->name}".($business->category ? " ({$business->category->name})" : '').($business->city ? ", {$business->city}" : '').".\n"
            ."Menu (id | name | price | section):\n{$catalog}\n\n"
            .'Already running: '.json_encode($stats['activeOffers'], JSON_UNESCAPED_UNICODE)."\n\n"
            ."Give exactly {$n} different ".match ($kind) {
                AiSuggestion::KIND_COMBO => 'COMBO suggestions only (every "type" must be "combo"): items people naturally eat or buy together. ',
                AiSuggestion::KIND_OFFER => 'OFFER suggestions only, no combos (type percent | flat | bogo): simple offers that bring in first customers. ',
                default => 'suggestions (type percent | flat | combo | bogo) that bring in first customers. ',
            }
        ."Do not repeat what is already running.\n"
        ."Rules: no discount above {$max}%; a combo costs at least {$ratio}% of its items’ total; use only menu ids above; "
        ."BOGO must give at most {$max}% free (e.g. Buy 3 Get 1).\n"
        .'Each suggestion: "type", "title" (short, English), '
        .'"message" (what customers see, Hinglish in Roman script, max 120 characters), '
        .'"reasoning" (1 sentence on why these items and prices fit, no sales claims), "product_ids" (menu ids; [] for a bill-level offer), '
        .'"value" (percent number, ₹ amount, or the combo price — the message must use exactly this number), "items" (combo only: [{"id":5,"qty":2}]), '
        .'"min_order" (₹ or null), "buy_qty"/"get_qty" (BOGO only), "validity_days" (1–30).'."\n"
        .'Shape: {"suggestions":[{...}]}';

        return [$system, $prompt];
    }

    /** @return array{0: string, 1: string} */
    private function salesPrompt(Business $business, array $stats, string $kind = AiSuggestion::KIND_SALES): array
    {
        $max = $this->guard->maxPercent();
        $ratio = (int) round((float) config('ai_advisor.rules.min_combo_price_ratio', 0.8) * 100);
        $catalog = implode("\n", array_map(fn ($p) => "{$p['id']} | {$p['name']} | ₹{$p['price']}".($p['category'] ? " | {$p['category']}" : ''), $stats['catalog']));
        $data = $stats;
        unset($data['catalog']);

        $system = 'You are the sales manager of a small Indian shop on Listee (local ordering + rewards app). '
            .'You study the shop’s real sales numbers and suggest offers that grow revenue without hurting profit. '
            .'Use only the data given. Reply with JSON only.';

        $prompt = "Shop: {$business->name}".($business->category ? " ({$business->category->name})" : '').($business->city ? ", {$business->city}" : '').".\n"
            ."Last {$stats['windowDays']} days of completed orders (aggregated):\n".json_encode($data, JSON_UNESCAPED_UNICODE)."\n\n"
            ."Menu (id | name | price | section):\n{$catalog}\n\n"
            .match ($kind) {
                AiSuggestion::KIND_COMBO => 'Give exactly '.$this->ai->ideasPerAnswer().' different COMBO suggestions only (every "type" must be "combo"): pair items that sell together, a meal for one, a bigger pack for groups. ',
                AiSuggestion::KIND_OFFER => 'Give exactly '.$this->ai->ideasPerAnswer().' different OFFER suggestions only, no combos (type percent | flat | bogo | happy_hour). Ideas: push slow items '
                    .'with a weak hour or weekday, a happy hour in the slowest hours, a bill-level offer to raise the average order value. ',
                default => 'Give exactly '.$this->ai->ideasPerAnswer().' different suggestions to raise sales. Ideas: pair items that sell together into a combo, push slow items '
                    .'with a weak hour or weekday, a happy hour in the slowest hours, a bill-level offer to raise the average order value. ',
            }
        ."Do not repeat an offer that is already active. A bill-level offer (product_ids []) works every day at all hours — for a day- or hour-specific deal, pick items.\n"
        ."Rules: no discount above {$max}%; a combo costs at least {$ratio}% of its items’ total; use only menu ids above; "
        .'BOGO must give at most '.$max.'% free (e.g. Buy 3 Get 1).'."\n"
        .'Each suggestion: "type" (percent | flat | combo | bogo | happy_hour), "title" (short, English), '
        .'"message" (what customers see, Hinglish in Roman script, max 120 characters, e.g. "Shaam 4–6 baje sabhi starters pe 15% off!"), '
        .'"reasoning" (1–2 sentences quoting the numbers above), "product_ids" (menu ids; [] for a bill-level offer), '
        .'"value" (percent number, ₹ amount, or the combo price — the message must use exactly this number), "items" (combo only: [{"id":5,"qty":2}] for quantities), "min_order" (₹ or null), "buy_qty"/"get_qty" (BOGO only), '
        .'"days" (e.g. ["mon","tue"] or [] for every day; item offers only), "time_window" (e.g. "16:00-18:00" or null; item offers only), '
        .'"validity_days" (1–30), "expected_impact" (e.g. "+10–15 orders a week").'."\n"
        .'Shape: {"suggestions":[{...}]}';

        return [$system, $prompt];
    }

    /** @return array{0: string, 1: string} */
    private function growthPrompt(Business $business, array $stats, array $catalog): array
    {
        $max = $this->guard->maxPercent();
        $items = implode(', ', array_map(fn ($p) => "{$p['name']} ₹{$p['price']}", array_slice($catalog, 0, 30)));

        $system = 'You are a customer growth advisor for a small Indian shop on Listee (local ordering + rewards app with '
            .'push notifications, coupons and loyalty coins). You find who to bring back and how, from aggregated numbers only. '
            .'Be respectful to customers — no spammy or pushy text. Reply with JSON only.';

        $prompt = "Shop: {$business->name}".($business->category ? " ({$business->category->name})" : '').($business->city ? ", {$business->city}" : '').".\n"
            ."Customer numbers for the last {$stats['windowDays']} days (aggregated, no personal data):\n".json_encode($stats, JSON_UNESCAPED_UNICODE)."\n"
            ."Hours are 0–23 local time. Some menu items: {$items}\n\n"
            .'Give exactly '.$this->ai->ideasPerAnswer().' suggestions, each a different type from: win_back (bring lapsed customers back), first_order (turn followers '
            .'into first-time buyers), loyalty (reward regulars), review_request (ask happy customers for a review), slow_hour_push '
            .'(fill the slowest hours), item_highlight (feature a strong item). Pick what the numbers need most.'."\n"
            .'Each: "type", "title" (short, English, for the owner), "segment" (one of: lapsed, followers, customers, everyone), '
            .'"push_title" (max 45 characters, Hinglish), "message" (the notification text, Hinglish in Roman script, max 150 '
            .'characters, friendly; if there is an offer write {CODE} where the coupon code goes and state the offer exactly — same % or ₹, no time limits, it works any time), '
            ."\"offer\" (optional: {\"type\":\"percent\"|\"flat\",\"value\":number,\"min_order\":number|null,\"validity_days\":number} — at most {$max}% — or null), "
            .'"best_send_time" (HH:MM between 08:00 and 21:30, from the peak hours), "reasoning" (quote the numbers), '
            .'"expected_result" (e.g. "8–12 lapsed customers come back").'."\n"
            .'Shape: {"suggestions":[{...}]}';

        return [$system, $prompt];
    }

    // ------------------------------------------------------------- helpers

    private function tz(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private function counter(): Repository
    {
        return Cache::store(config('cache.limiter') ?: 'file');
    }

    private function refreshKey(Business $business, string $kind): string
    {
        return 'ai-advisor-refresh:'.$business->id.':'.$kind.':'.now($this->tz())->format('Y-m-d');
    }
}
