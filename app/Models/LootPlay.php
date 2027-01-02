<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One finished play of Listee Loot at a shop. A trial: nothing is won with it. */
class LootPlay extends Model
{
    public const SOURCES = ['web', 'app'];

    protected $fillable = ['business_id', 'customer_id', 'source', 'caught', 'won'];

    protected function casts(): array
    {
        return ['caught' => 'integer', 'won' => 'boolean'];
    }
}
