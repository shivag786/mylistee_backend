<?php

namespace App\Http\Resources\Admin;

use App\Enums\BusinessStatus;
use App\Models\Business;
use App\Services\QrService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin Business
 */
class AdminBusinessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            // What the shop's permanent QR opens (same as the owner's QR page).
            'qrUrl' => app(QrService::class)->profileUrl((string) $this->slug),
            'ownerName' => $this->owner?->name,
            'ownerEmail' => $this->owner?->email,
            // What the owner signs in with. Their PIN is never readable; an admin can only reset it.
            'ownerMobile' => $this->owner?->phone,
            'category' => $this->category?->name,
            'categoryId' => $this->category?->uuid,
            // Editable business details (for the admin edit form).
            'description' => $this->description,
            'address' => $this->address,
            // Returned so the admin edit form can show and correct them; a
            // business missing either is invisible to distance sorting.
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'facebook' => $this->facebook,
            'instagram' => $this->instagram,
            'whatsapp' => $this->whatsapp,
            'gst' => $this->gst,
            'openingTime' => $this->opening_time ? substr((string) $this->opening_time, 0, 5) : null,
            'closingTime' => $this->closing_time ? substr((string) $this->closing_time, 0, 5) : null,
            'logoUrl' => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null,
            'coverUrl' => $this->cover_path ? Storage::disk('public')->url($this->cover_path) : null,
            'status' => $this->status instanceof BusinessStatus ? $this->status->value : $this->status,
            'verified' => (bool) $this->verified,
            'featured' => (bool) $this->featured,
            // The owner's own switches, for the admin to see.
            'onlinePayHidden' => (bool) $this->online_pay_hidden,
            'ordersPaused' => (bool) $this->orders_paused,
            'tableOrdersPaused' => (bool) $this->table_orders_paused,
            'averageRating' => (float) $this->average_rating,
            'totalReviews' => (int) $this->total_reviews,
            'totalVisits' => (int) $this->total_visits,
            'totalSpins' => (int) $this->total_spins,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
