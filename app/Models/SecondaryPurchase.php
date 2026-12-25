<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** «المشتريات الثانوية»: a log of its own; nothing is posted. */
#[Unguarded]
class SecondaryPurchase extends Model
{
    public const STATUSES = SecondarySale::STATUSES;

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'charged_amount' => 'integer',
            'purchased_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(SecondarySale::class, 'secondary_sale_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
