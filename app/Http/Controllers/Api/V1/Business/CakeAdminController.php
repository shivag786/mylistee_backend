<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessCakeSetting;
use App\Models\CakeDesign;
use App\Models\CakeOrder;
use App\Services\CakeOrderService;
use App\Services\ImageStorageService;
use App\Support\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The shop's side of custom cakes (web panel and vendor app):
 *   GET/PUT  /business/cakes/settings          rates and rules — all the shop's
 *   GET      /business/cakes/designs           the design gallery
 *   POST     /business/cakes/designs           add (multipart, photo)
 *   POST     /business/cakes/designs/{uuid}    edit (multipart, photo optional)
 *   DELETE   /business/cakes/designs/{uuid}
 *   GET      /business/cake-orders?tab=        requests / today / tomorrow / week / done
 *   GET      /business/cake-orders/{uuid}
 *   PATCH    /business/cake-orders/{uuid}      accept, decline, advance, confirm, making, ready, complete, cancel
 *   POST     /business/cake-orders/{uuid}/photo  the finished cake
 */
class CakeAdminController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly CakeOrderService $cakes,
        private readonly ImageStorageService $images,
    ) {}

    /** The shop, if the admin has the module on for its category. */
    private function shop(Request $request): Business
    {
        $business = $this->business($request);
        if (! $business->customCakesAvailable()) {
            throw new HttpResponseException(ApiResponse::error('Custom cakes are not available for this shop.', status: 403));
        }

        return $business;
    }

    public function settings(Request $request): JsonResponse
    {
        $business = $this->shop($request);

        return ApiResponse::success([
            ...$this->cakes->presentSettings($business->cakeSettings(), true),
            'onlineAdvance' => $this->cakes->onlineAdvance($business),
        ], 'Cake settings.');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $item = fn (string $key, int $max) => [
            $key => ['sometimes', 'array', "max:{$max}"],
            "{$key}.*.name" => ['required', 'string', 'max:40'],
            "{$key}.*.price" => ['required', 'numeric', 'min:0', 'max:100000'],
            "{$key}.*.on" => ['sometimes', 'boolean'],
        ];
        $v = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            ...$item('flavours', 30),
            'weights' => ['sometimes', 'array', 'min:1', 'max:15'],
            'weights.*' => ['numeric', 'min:0.25', 'max:50'],
            'eggless' => ['sometimes', 'boolean'],
            'egglessExtra' => ['sometimes', 'numeric', 'min:0', 'max:5000'],
            ...$item('styles', 12),
            'styles.*.perKg' => ['sometimes', 'boolean'],
            'styles.*.slow' => ['sometimes', 'boolean'],
            ...$item('shapes', 12),
            ...$item('extras', 20),
            'leadHours' => ['sometimes', 'integer', 'min:0', 'max:336'],
            'slowLeadHours' => ['sometimes', 'integer', 'min:0', 'max:336'],
            'maxPerDay' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'maxDaysAhead' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'closedDates' => ['sometimes', 'array', 'max:60'],
            'closedDates.*' => ['date_format:Y-m-d'],
            'slots' => ['sometimes', 'array', 'min:1', 'max:12'],
            'slots.*' => ['string', 'regex:/^\d{2}:\d{2}-\d{2}:\d{2}$/'],
            'cancelHours' => ['sometimes', 'integer', 'min:0', 'max:168'],
            'advanceMode' => ['sometimes', Rule::in(BusinessCakeSetting::ADVANCE_MODES)],
            'advanceVia' => ['sometimes', Rule::in(['listee', 'shop'])],
            'pickup' => ['sometimes', 'boolean'],
            'delivery' => ['sometimes', 'boolean'],
            'deliveryFee' => ['sometimes', 'numeric', 'min:0', 'max:5000'],
            'midnight' => ['sometimes', 'boolean'],
            'midnightFee' => ['sometimes', 'numeric', 'min:0', 'max:5000'],
            'priceMode' => ['sometimes', Rule::in(BusinessCakeSetting::PRICE_MODES)],
            'messageMax' => ['sometimes', 'integer', 'min:10', 'max:80'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);

        $map = [
            'enabled' => 'enabled', 'flavours' => 'flavours', 'weights' => 'weights', 'eggless' => 'eggless',
            'egglessExtra' => 'eggless_extra', 'styles' => 'styles', 'shapes' => 'shapes', 'extras' => 'extras',
            'leadHours' => 'lead_hours', 'slowLeadHours' => 'slow_lead_hours', 'maxPerDay' => 'max_per_day',
            'maxDaysAhead' => 'max_days_ahead', 'closedDates' => 'closed_dates', 'slots' => 'slots',
            'cancelHours' => 'cancel_hours', 'advanceMode' => 'advance_mode', 'advanceVia' => 'advance_via', 'pickup' => 'pickup',
            'delivery' => 'delivery', 'deliveryFee' => 'delivery_fee', 'midnight' => 'midnight',
            'midnightFee' => 'midnight_fee', 'priceMode' => 'price_mode', 'messageMax' => 'message_max', 'note' => 'note',
        ];
        $business = $this->shop($request);
        $s = $business->cakeSettings();
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $v)) {
                $s->{$col} = $v[$in];
            }
        }
        if (isset($v['closedDates'])) {
            $s->closed_dates = array_values(array_unique($v['closedDates']));
        }
        if (! $s->pickup && ! $s->delivery && ! $s->midnight) {
            $s->pickup = true;
        }
        $s->business_id = $business->id;
        $s->save();

        return ApiResponse::success([
            ...$this->cakes->presentSettings($s->fresh(), true),
            'onlineAdvance' => $this->cakes->onlineAdvance($business),
        ], 'Cake settings saved.');
    }

    public function designs(Request $request): JsonResponse
    {
        $business = $this->shop($request);
        $s = $business->cakeSettings();

        return ApiResponse::success(
            $business->cakeDesigns()->get()->map(fn ($d) => $this->cakes->presentDesign($d, $s, true))->values(),
            'Cake designs.',
        );
    }

    public function storeDesign(Request $request): JsonResponse
    {
        $business = $this->shop($request);
        if ($business->cakeDesigns()->count() >= 120) {
            return ApiResponse::error('You can keep up to 120 designs. Delete some old ones first.', status: 422);
        }
        $v = $this->validateDesign($request, true);
        $stored = $this->images->storeWithThumb($request->file('photo'), 'cakes/'.$business->id.'/designs');
        try {
            // Newest first: same sort_order, then the higher id wins.
            $design = CakeDesign::create([
                ...$this->designFields($v),
                'business_id' => $business->id,
                'image_path' => $stored['path'],
                'thumb_path' => $stored['thumb'],
                'sort_order' => 0,
            ]);
        } catch (\Throwable $e) {
            $this->images->delete($stored['path']);
            $this->images->delete($stored['thumb']);
            throw $e;
        }

        return ApiResponse::success($this->cakes->presentDesign($design, $business->cakeSettings(), true), 'Design added.', 201);
    }

    public function updateDesign(Request $request, string $uuid): JsonResponse
    {
        $business = $this->shop($request);
        $design = CakeDesign::where('business_id', $business->id)->where('uuid', $uuid)->firstOrFail();
        $v = $this->validateDesign($request, false);
        $fields = $this->designFields($v);
        if ($request->hasFile('photo')) {
            $stored = $this->images->storeWithThumb($request->file('photo'), 'cakes/'.$business->id.'/designs');
            $this->images->delete($design->image_path);
            if ($design->thumb_path !== $design->image_path) {
                $this->images->delete($design->thumb_path);
            }
            $fields['image_path'] = $stored['path'];
            $fields['thumb_path'] = $stored['thumb'];
        }
        $design->update($fields);

        return ApiResponse::success($this->cakes->presentDesign($design->fresh(), $business->cakeSettings(), true), 'Design saved.');
    }

    public function destroyDesign(Request $request, string $uuid): JsonResponse
    {
        $business = $this->shop($request);
        $design = CakeDesign::where('business_id', $business->id)->where('uuid', $uuid)->firstOrFail();
        $used = CakeOrder::where('design_id', $design->id)->exists();
        if (! $used) {
            $this->images->delete($design->image_path);
            if ($design->thumb_path !== $design->image_path) {
                $this->images->delete($design->thumb_path);
            }
        }
        $design->delete();

        return ApiResponse::success(message: 'Design deleted.');
    }

    /** @return array<string, mixed> */
    private function validateDesign(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:60'],
            'photo' => [$creating ? 'required' : 'nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            // An empty value clears the list (a form can't send an empty array).
            'occasions' => ['sometimes', 'nullable', 'array', 'max:7'],
            'occasions.*' => [Rule::in(CakeDesign::OCCASIONS)],
            'forWhom' => ['sometimes', 'nullable', 'array', 'max:6'],
            'forWhom.*' => [Rule::in(CakeDesign::FOR_WHOM)],
            'extra' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'minWeight' => ['sometimes', 'numeric', 'min:0.25', 'max:50'],
            'style' => ['sometimes', 'nullable', 'string', 'max:40'],
            'shape' => ['sometimes', 'nullable', 'string', 'max:40'],
            'active' => ['sometimes', 'boolean'],
        ], ['photo.required' => 'Add a photo of the cake.']);
    }

    /** @param  array<string, mixed>  $v @return array<string, mixed> */
    private function designFields(array $v): array
    {
        $map = ['name' => 'name', 'occasions' => 'occasions', 'forWhom' => 'for_whom', 'extra' => 'extra', 'minWeight' => 'min_weight', 'style' => 'style', 'shape' => 'shape', 'active' => 'active'];
        $out = [];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $v)) {
                $out[$col] = $v[$in];
            }
        }
        foreach (['occasions', 'for_whom'] as $list) {
            if (array_key_exists($list, $out) && $out[$list] === null) {
                $out[$list] = [];
            }
        }
        if (isset($out['name'])) {
            $out['name'] = trim((string) $out['name']);
        }

        return $out;
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'tab' => ['nullable', Rule::in(['requests', 'today', 'tomorrow', 'week', 'upcoming', 'done'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $business = $this->shop($request);
        $s = $business->cakeSettings();
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $today = now($tz)->toDateString();
        $tomorrow = now($tz)->addDay()->toDateString();
        $weekEnd = now($tz)->addDays(6)->toDateString();
        $base = fn () => CakeOrder::where('business_id', $business->id);
        $active = ['accepted', 'confirmed', 'making', 'ready'];

        $tab = $v['tab'] ?? 'requests';
        $q = $base()->with(['business', 'design']);
        if (! empty($v['date'])) {
            $q->whereDate('due_date', $v['date'])->whereIn('status', [...$active, 'completed']);
        } else {
            match ($tab) {
                'requests' => $q->where('status', 'requested'),
                'today' => $q->whereDate('due_date', $today)->whereIn('status', [...$active, 'completed']),
                'tomorrow' => $q->whereDate('due_date', $tomorrow)->whereIn('status', [...$active, 'completed']),
                'week' => $q->whereBetween('due_date', [$today, $weekEnd])->whereIn('status', [...$active, 'completed']),
                'upcoming' => $q->where('due_date', '>=', $today)->whereIn('status', $active),
                'done' => $q->whereIn('status', ['completed', 'declined', 'cancelled'])->orderByDesc('due_date'),
            };
        }
        $items = $q->orderBy('due_at')->limit(200)->get()->map(fn ($o) => $this->cakes->present($o, true))->values();

        $count = fn ($cb) => $cb($base())->count();

        return ApiResponse::success([
            'items' => $items,
            'counts' => [
                'requests' => $count(fn ($q) => $q->where('status', 'requested')),
                'today' => $count(fn ($q) => $q->whereDate('due_date', $today)->whereIn('status', $active)),
                'tomorrow' => $count(fn ($q) => $q->whereDate('due_date', $tomorrow)->whereIn('status', $active)),
                'week' => $count(fn ($q) => $q->whereBetween('due_date', [$today, $weekEnd])->whereIn('status', $active)),
                'unpaid' => $count(fn ($q) => $q->where('status', 'accepted')),
            ],
            'days' => $this->cakes->days($business, $s, 6),
            'enabled' => (bool) $s->enabled,
        ], 'Cake orders.');
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->cakes->present($this->find($request, $uuid), true), 'Cake order.');
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $v = $request->validate([
            'action' => ['required', Rule::in(['accept', 'decline', 'advance', 'confirm', 'making', 'ready', 'complete', 'cancel'])],
            'price' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            // A quick (photo + note) order: what the shop will make.
            'flavour' => ['nullable', 'string', 'max:60'],
            'weight' => ['nullable', 'numeric', 'min:0.25', 'max:50'],
            'reason' => ['nullable', 'string', 'max:200'],
            'method' => ['nullable', Rule::in(['cash', 'upi', 'card', 'online'])],
        ]);
        $order = $this->cakes->act($this->find($request, $uuid), $v['action'], $v);
        $message = [
            'accept' => 'Order accepted.', 'decline' => 'Order declined.', 'advance' => 'Advance marked received.',
            'confirm' => 'Order confirmed.', 'making' => 'Marked as making.', 'ready' => 'Marked ready.',
            'complete' => 'Handed over.', 'cancel' => 'Order cancelled.',
        ][$v['action']];

        return ApiResponse::success($this->cakes->present($order, true), $message);
    }

    public function photo(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['photo' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240']]);
        $order = $this->cakes->finishedPhoto($this->find($request, $uuid), $request->file('photo'));

        return ApiResponse::success($this->cakes->present($order, true), 'Photo added. The customer can see it.');
    }

    private function find(Request $request, string $uuid): CakeOrder
    {
        return CakeOrder::where('business_id', $this->shop($request)->id)->where('uuid', $uuid)->with('business')->firstOrFail();
    }
}
