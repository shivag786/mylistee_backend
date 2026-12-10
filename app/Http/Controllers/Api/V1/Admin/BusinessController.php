<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AdminBusinessResource;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Services\AuditService;
use App\Services\ImageStorageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Business management for the Super Admin (document/phase/14 §Business
 * Management). Businesses are never hard-deleted — only status changes.
 */
class BusinessController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly ImageStorageService $images,
    ) {}

    /** GET /admin/businesses */
    public function index(Request $request): JsonResponse
    {
        $query = Business::query()
            ->with(['owner:id,name,email,phone,pin_plain', 'category:id,name'])
            ->when($request->string('search')->trim()->value(), function ($q, $search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            })
            ->when($request->string('status')->trim()->value(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('verified') || $request->query('verified') === 'false', function ($q) use ($request): void {
                $q->where('verified', $request->boolean('verified'));
            });

        $sort = $request->string('sort')->value() ?: 'newest';
        match ($sort) {
            'name' => $query->orderBy('name'),
            'rating' => $query->orderByDesc('average_rating'),
            default => $query->latest('id'),
        };

        $page = $query->paginate((int) $request->integer('perPage', 20));

        return ApiResponse::success(
            AdminBusinessResource::collection($page->getCollection()),
            'Businesses retrieved.',
            meta: $this->pageMeta($page),
        );
    }

    /** GET /admin/businesses/{uuid} */
    public function show(string $uuid): JsonResponse
    {
        $business = Business::with(['owner:id,name,email', 'category:id,name'])
            ->where('uuid', $uuid)->first();

        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        return ApiResponse::success(new AdminBusinessResource($business), 'Business retrieved.');
    }

    /** PATCH /admin/businesses/{uuid}/status */
    /** PUT /admin/businesses/{uuid} — edit business information. */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $business = Business::where('uuid', $uuid)->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'category_id' => ['nullable', 'string'], // category uuid
            'description' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:255'],
            // Discovery sorts by distance, and a business without coordinates
            // has none to sort by -- it sinks to the bottom of every nearby
            // list. Admins need to be able to fill these in when an owner
            // skipped them during registration.
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:160'],
            'website' => ['nullable', 'string', 'max:200'],
            'facebook' => ['nullable', 'string', 'max:200'],
            'instagram' => ['nullable', 'string', 'max:200'],
            'whatsapp' => ['nullable', 'string', 'max:20'],
            'gst' => ['nullable', 'string', 'max:40'],
            'opening_time' => ['nullable', 'date_format:H:i'],
            'closing_time' => ['nullable', 'date_format:H:i'],
            'status' => ['nullable', Rule::enum(BusinessStatus::class)],
            // The mobile number the owner signs in with (not the shop's display phone).
            'owner_mobile' => [
                'nullable', 'string', 'digits:10', 'regex:/^[6-9]\d{9}$/',
                Rule::unique('users', 'phone')->ignore($business->owner_id),
            ],
        ], [
            'owner_mobile.digits' => 'Enter a 10-digit mobile number.',
            'owner_mobile.regex' => 'Enter a valid Indian mobile number.',
            'owner_mobile.unique' => 'Another account already uses this mobile number.',
        ]);

        $attributes = $validated;
        $newMobile = $attributes['owner_mobile'] ?? null;
        unset($attributes['owner_mobile']);
        if (array_key_exists('category_id', $attributes)) {
            $attributes['category_id'] = $attributes['category_id']
                ? BusinessCategory::where('uuid', $attributes['category_id'])->value('id')
                : null;
        }

        $business->update($attributes);
        $this->audit->log($request->user(), 'business.update', $business, "Updated business {$business->name}");

        // Change the owner's login mobile. They sign in with the new number and
        // the same PIN from now on.
        $owner = $business->owner;
        if ($newMobile !== null && $owner !== null && $owner->phone !== $newMobile) {
            $old = $owner->phone;
            $owner->forceFill(['phone' => $newMobile])->save();
            $this->audit->log(
                $request->user(),
                'business.owner_mobile',
                $business,
                "Changed owner login mobile for {$business->name}",
                ['from' => $old, 'to' => $newMobile],
            );
        }

        return ApiResponse::success(
            new AdminBusinessResource($business->fresh(['owner', 'category'])),
            'Business updated.',
        );
    }

    /** POST /admin/businesses/{uuid}/image — upload/replace the logo or banner. */
    public function uploadImage(Request $request, string $uuid): JsonResponse
    {
        $business = Business::where('uuid', $uuid)->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        $validated = $request->validate([
            'type' => ['required', Rule::in(['logo', 'cover'])],
            'image' => ['required', 'image', 'max:4096'],
        ]);

        $file = $request->file('image');
        if ($validated['type'] === 'logo') {
            $this->images->delete($business->logo_path);
            $business->logo_path = $this->images->store($file, 'businesses/logos');
        } else {
            $this->images->delete($business->cover_path);
            $business->cover_path = $this->images->store($file, 'businesses/covers');
        }
        $business->save();
        $this->audit->log($request->user(), 'business.image', $business, "Updated {$validated['type']} for {$business->name}");

        return ApiResponse::success(
            new AdminBusinessResource($business->fresh(['owner', 'category'])),
            'Image updated.',
        );
    }

    public function updateStatus(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(BusinessStatus::class)],
        ]);

        $business = Business::where('uuid', $uuid)->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        $business->update(['status' => $validated['status']]);
        $this->audit->log(
            $request->user(),
            'business.status',
            $business,
            "Set status to {$validated['status']}",
            ['status' => $validated['status']],
        );

        return ApiResponse::success(new AdminBusinessResource($business->fresh(['owner', 'category'])), 'Business updated.');
    }

    /** PATCH /admin/businesses/{uuid}/verify — toggle verified. */
    public function verify(Request $request, string $uuid): JsonResponse
    {
        return $this->toggle($request, $uuid, 'verified', 'business.verify');
    }

    /** PATCH /admin/businesses/{uuid}/feature — toggle featured. */
    public function feature(Request $request, string $uuid): JsonResponse
    {
        return $this->toggle($request, $uuid, 'featured', 'business.feature');
    }

    /** PATCH /admin/businesses/{uuid}/online-pay -- hide or show "Pay online" for this shop. */
    public function onlinePay(Request $request, string $uuid): JsonResponse
    {
        return $this->toggle($request, $uuid, 'online_pay_hidden', 'business.online_pay');
    }

    /** PATCH /admin/businesses/{uuid}/ordering — customers can order on Listee (or menu only). */
    public function ordering(Request $request, string $uuid): JsonResponse
    {
        $response = $this->toggle($request, $uuid, 'ordering_approved', 'business.ordering');
        $business = Business::where('uuid', $uuid)->with('owner')->first();
        // Tell the owner the good news.
        if ($business?->ordering_approved && $business->owner) {
            try {
                app(\App\Services\NotificationService::class)->notify(
                    $business->owner,
                    \App\Enums\NotificationType::System,
                    'Ordering is ON for '.$business->name.' 🎉',
                    $business->orders_paused
                        ? 'Listee has allowed ordering. Turn on "Online orders" on the Home screen of the app to start taking orders.'
                        : 'Customers can now order from your menu on Listee. New orders will ring on your phone.',
                    ['link' => '/business/orders'],
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $response;
    }

    /** Admin presses "Send welcome": the approved listee_vendor_welcome WhatsApp goes to the owner. */
    public function sendWelcome(Request $request, string $uuid): JsonResponse
    {
        $business = Business::where('uuid', $uuid)->with('owner')->firstOrFail();
        $phone = (string) ($business->owner?->phone ?: $business->whatsapp ?: $business->phone);
        $template = \App\Models\WhatsAppTemplate::where('name', 'listee_vendor_welcome')->first();
        if ($template === null || $phone === '') {
            return ApiResponse::error($template === null
                ? 'The listee_vendor_welcome template is not in WhatsApp → Templates. Sync templates first.'
                : 'This shop has no mobile number.', null, 422);
        }

        $message = app(\App\Services\WhatsApp\WhatsAppSender::class)->send(
            template: $template,
            phone: $phone,
            purpose: 'vendor_welcome',
            context: \App\Services\WhatsApp\WhatsAppSender::shopContext($business),
            typed: [
                'body.0' => $business->owner?->name ?: $business->name,
                'body.1' => $business->name,
                'body.2' => 'https://play.google.com/store/apps/details?id=org.listee.business',
            ],
            businessId: $business->id,
            ref: 'welcome:'.$business->uuid.':'.now()->toDateString(),
        );
        $this->audit->log($request->user(), 'business.welcome', $business, "WhatsApp welcome to {$business->name}: {$message->status}");

        if ($message->status === 'failed') {
            return ApiResponse::error('Not sent: '.$message->error, null, 422);
        }

        return ApiResponse::success(['status' => $message->status], 'Welcome message sent on WhatsApp.');
    }

    private function toggle(Request $request, string $uuid, string $column, string $action): JsonResponse
    {
        $business = Business::where('uuid', $uuid)->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        $business->update([$column => ! $business->{$column}]);
        $this->audit->log($request->user(), $action, $business, ucfirst($column).': '.($business->{$column} ? 'on' : 'off'));

        return ApiResponse::success(new AdminBusinessResource($business->fresh(['owner', 'category'])), 'Business updated.');
    }

    /**
     * @param  \Illuminate\Pagination\LengthAwarePaginator<int, Business>  $page
     * @return array<string, int>
     */
    private function pageMeta($page): array
    {
        return [
            'currentPage' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'perPage' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}
