<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business paid for an SMS package (Lipa Namba reference given); credits
 * are added when CareSmart approves it.
 */
#[Fillable([
    'business_id', 'sms_package_id', 'requested_by', 'package_name', 'credits', 'amount',
    'payment_reference', 'status', 'admin_note', 'reviewed_by', 'reviewed_at',
])]
class SmsTopupRequest extends Model
{
    protected function casts(): array
    {
        return ['credits' => 'integer', 'amount' => 'decimal:2', 'reviewed_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
