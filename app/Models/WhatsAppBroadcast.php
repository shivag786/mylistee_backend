<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One WhatsApp greeting from Listee to all its customers or all shops. */
class WhatsAppBroadcast extends Model
{
    protected $table = 'whatsapp_broadcasts';

    protected $fillable = ['template_id', 'plain_template_id', 'audience', 'recipients', 'estimated_cost', 'created_by', 'finished_at'];

    protected function casts(): array
    {
        return ['estimated_cost' => 'float', 'finished_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (WhatsAppBroadcast $broadcast): void {
            $broadcast->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<WhatsAppTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'template_id');
    }

    /** @return BelongsTo<WhatsAppTemplate, $this> for people without a name */
    public function plainTemplate(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'plain_template_id');
    }

    /** Start of the `ref` on each of its messages, so its results can be counted. */
    public function refPrefix(): string
    {
        return "broadcast:{$this->id}:";
    }
}
