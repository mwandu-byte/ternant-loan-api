<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business's request for its own SMS sender name. CareSmart registers it
 * with Kilakona, then approves it here; only an approved one is used.
 */
#[Fillable(['business_id', 'requested_by', 'sender_id', 'purpose', 'status', 'admin_note', 'reviewed_by', 'reviewed_at'])]
class SmsSenderId extends Model
{
    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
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
