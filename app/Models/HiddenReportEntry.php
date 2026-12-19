<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An entry the shop hid from Reports & history (a bill, a cash in/out, a khata payment). */
class HiddenReportEntry extends Model
{
    public const ORDER = 'order';

    public const CASH = 'cash';

    public const KHATA = 'khata';

    protected $fillable = ['business_id', 'entry_type', 'entry_id', 'hidden_by'];
}
