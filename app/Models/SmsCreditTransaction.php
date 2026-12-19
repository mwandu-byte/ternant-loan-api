<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Ledger of every change to a business's SMS credits. */
#[Fillable(['business_id', 'change', 'balance_after', 'reason', 'reference', 'user_id'])]
class SmsCreditTransaction extends Model
{
    protected function casts(): array
    {
        return ['change' => 'integer', 'balance_after' => 'integer'];
    }
}
