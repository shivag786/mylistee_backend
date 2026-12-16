<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A WhatsApp recharge pack the admin sells: the shop pays `price`, and gets
 * `credit` ₹ of balance (kind balance) or `credits` utility messages (kind utility).
 */
class WhatsAppPack extends Model
{
    protected $table = 'whatsapp_packs';

    protected $fillable = ['name', 'price', 'credit', 'tag', 'is_active', 'position', 'kind', 'credits'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'credit' => 'decimal:2',
            'is_active' => 'boolean',
            'position' => 'integer',
            'credits' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $pack): void {
            $pack->uuid ??= (string) Str::uuid();
        });
    }
}
