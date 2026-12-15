<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A WhatsApp offer the shop filled in and saved, to send now or later. */
class WhatsAppOfferDraft extends Model
{
    protected $table = 'whatsapp_offer_drafts';

    protected $fillable = ['business_id', 'kind', 'values', 'audience', 'phones', 'times_sent', 'last_sent_at'];

    protected function casts(): array
    {
        return [
            'values' => 'array',
            'phones' => 'array',
            'times_sent' => 'integer',
            'last_sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (WhatsAppOfferDraft $draft): void {
            $draft->uuid ??= (string) Str::uuid();
        });
    }
}
