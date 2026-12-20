<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\CakeOrder;
use App\Services\CakeOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Customers ordering a custom cake:
 *   GET  /businesses/{slug}/cakes            the shop's options, designs and open days
 *   POST /businesses/{slug}/cake-orders      send the order (multipart, with photos)
 *   GET  /cake-orders, /cake-orders/{uuid}   my cake orders
 *   POST /cake-orders/{uuid}/pay | verify    pay the advance online
 *   POST /cake-orders/{uuid}/confirm         agree to the shop's price (no advance)
 *   POST /cake-orders/{uuid}/cancel
 *   POST /cake-orders/{uuid}/react           love the finished photo / ask a change
 */
class CakeOrderController extends Controller
{
    public function __construct(private readonly CakeOrderService $cakes) {}

    private function shop(string $slug): Business
    {
        return Business::where('slug', $slug)->where('status', BusinessStatus::Active)->firstOrFail();
    }

    public function show(string $slug): JsonResponse
    {
        $business = $this->shop($slug);
        $s = $business->cakeSettings();
        $open = $s->enabled && $business->customCakesAvailable();

        return ApiResponse::success([
            'business' => [
                'slug' => $business->slug,
                'name' => $business->name,
                'phone' => $business->phone,
                'logoUrl' => $business->logo_path ? Storage::disk('public')->url($business->logo_path) : null,
            ],
            'open' => $open,
            'settings' => $open ? $this->cakes->presentSettings($s) : null,
            'designs' => $open ? $business->cakeDesigns()->where('active', true)->get()
                ->map(fn ($d) => $this->cakes->presentDesign($d, $s))->values() : [],
            'days' => $open ? array_map(fn ($d) => ['date' => $d['date'], 'state' => $d['state']], $this->cakes->days($business, $s)) : [],
            'onlineAdvance' => $open && $this->cakes->onlineAdvance($business),
            // A design order is priced and paid straight away (no waiting for the shop's price).
            'payNow' => $open && $this->cakes->instantPay($business, $s),
        ], 'Custom cakes.');
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $business = $this->shop($slug);
        $v = $request->validate([
            // quick: just a photo and/or a note — the shop sends the price.
            'mode' => ['nullable', Rule::in(['design', 'quick'])],
            'designId' => ['nullable', 'string', 'max:40'],
            'occasion' => ['nullable', Rule::in(CakeOrder::OCCASIONS)],
            'forWhom' => ['nullable', Rule::in(CakeOrder::FOR_WHOM)],
            'age' => ['nullable', 'integer', 'min:1', 'max:120'],
            'flavour' => ['required_unless:mode,quick', 'nullable', 'string', 'max:60'],
            'weight' => ['required_unless:mode,quick', 'nullable', 'numeric', 'min:0.25', 'max:50'],
            'people' => ['nullable', 'integer', 'min:1', 'max:500'],
            'eggless' => ['nullable', 'boolean'],
            'style' => ['nullable', 'string', 'max:40'],
            'shape' => ['nullable', 'string', 'max:40'],
            'extras' => ['nullable', 'array', 'max:10'],
            'extras.*.name' => ['required', 'string', 'max:40'],
            'extras.*.qty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'message' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:1000'],
            'fulfilment' => ['nullable', Rule::in(['pickup', 'delivery', 'midnight'])],
            'address' => ['nullable', 'string', 'max:400'],
            'date' => ['required', 'date_format:Y-m-d'],
            'slot' => ['required', 'string', 'regex:/^\d{2}:\d{2}-\d{2}:\d{2}$/'],
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^[0-9+\-\s]{10,20}$/'],
            'photos' => ['nullable', 'array', 'max:3'],
            'photos.*' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            'printPhoto' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ], [
            'phone.regex' => 'Enter a valid mobile number.',
            'photos.*.image' => 'Each photo must be a picture (JPG, PNG or WebP).',
            'photos.*.max' => 'Each photo can be up to 10 MB.',
            'photos.max' => 'Add up to 3 photos.',
            'flavour.required_unless' => 'Pick a flavour.',
            'weight.required_unless' => 'Pick a size.',
        ]);
        // Multipart sends everything as text: read the yes/no and the list properly.
        $v['eggless'] = $request->boolean('eggless');

        $order = $this->cakes->create(
            $business,
            $request->user(),
            $v,
            array_values($request->file('photos', [])),
            $request->file('printPhoto'),
            $request->header('X-Client') === 'app' ? 'app' : 'web',
        );

        return ApiResponse::success(
            $this->cakes->present($order),
            $order->status === 'accepted' ? 'Order saved. Pay the advance to book your cake.' : 'Cake order sent. The shop will reply soon.',
            201,
        );
    }

    /** POST /cake-orders/{uuid}/edit — change the order before the advance is paid. */
    public function edit(Request $request, string $uuid): JsonResponse
    {
        $order = $this->mine($request, $uuid);
        $v = $request->validate([
            'flavour' => ['sometimes', 'nullable', 'string', 'max:60'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0.25', 'max:50'],
            'eggless' => ['sometimes', 'boolean'],
            'message' => ['sometimes', 'nullable', 'string', 'max:80'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'fulfilment' => ['sometimes', Rule::in(['pickup', 'delivery', 'midnight'])],
            'address' => ['sometimes', 'nullable', 'string', 'max:400'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'slot' => ['sometimes', 'string', 'regex:/^\d{2}:\d{2}-\d{2}:\d{2}$/'],
            'photos' => ['nullable', 'array', 'max:3'],
            'photos.*' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ], [
            'photos.*.image' => 'Each photo must be a picture (JPG, PNG or WebP).',
            'photos.*.max' => 'Each photo can be up to 10 MB.',
        ]);
        if ($request->has('eggless')) {
            $v['eggless'] = $request->boolean('eggless');
        }
        unset($v['photos']);

        $order = $this->cakes->update($order, $v, array_values($request->file('photos', [])));

        return ApiResponse::success($this->cakes->present($order), 'Changes sent. The shop will send the price again.');
    }

    private function mine(Request $request, string $uuid): CakeOrder
    {
        return CakeOrder::where('uuid', $uuid)->where('customer_id', $request->user()->id)->with('business')->firstOrFail();
    }

    public function index(Request $request): JsonResponse
    {
        $items = CakeOrder::where('customer_id', $request->user()->id)
            ->with(['business', 'design'])->orderByDesc('due_date')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($o) => $this->cakes->present($o))->values();

        return ApiResponse::success($items, 'My cake orders.');
    }

    public function showMine(Request $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->cakes->present($this->mine($request, $uuid)), 'Cake order.');
    }

    public function pay(Request $request, string $uuid): JsonResponse
    {
        $part = $request->validate(['part' => ['nullable', Rule::in(['advance', 'balance'])]])['part'] ?? 'advance';

        return ApiResponse::success(['checkout' => $this->cakes->checkout($this->mine($request, $uuid), $part)], 'Checkout.');
    }

    public function verify(Request $request, string $uuid): JsonResponse
    {
        $v = $request->validate([
            'razorpayOrderId' => ['required', 'string'],
            'razorpayPaymentId' => ['required', 'string'],
            'razorpaySignature' => ['required', 'string'],
        ]);
        $order = $this->cakes->verify($this->mine($request, $uuid), $v['razorpayOrderId'], $v['razorpayPaymentId'], $v['razorpaySignature']);

        return ApiResponse::success($this->cakes->present($order), 'Payment received. Thank you!');
    }

    public function confirm(Request $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->cakes->present($this->cakes->confirmPrice($this->mine($request, $uuid))), 'Order confirmed.');
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->cakes->present($this->cakes->cancelByCustomer($this->mine($request, $uuid))), 'Cake order cancelled.');
    }

    public function react(Request $request, string $uuid): JsonResponse
    {
        $v = $request->validate([
            'reaction' => ['required', Rule::in(['approved', 'change'])],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $order = $this->cakes->react($this->mine($request, $uuid), $v['reaction'], $v['note'] ?? null);

        return ApiResponse::success($this->cakes->present($order), $v['reaction'] === 'change' ? 'The shop will see your change.' : 'Thanks — the shop will be happy!');
    }
}
