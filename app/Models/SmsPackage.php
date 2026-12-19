<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** An SMS credit bundle CareSmart sells (e.g. 1,000 SMS for TZS 25,000). */
#[Fillable(['name', 'credits', 'price', 'is_active', 'sort_order'])]
class SmsPackage extends Model
{
    protected function casts(): array
    {
        return ['credits' => 'integer', 'price' => 'decimal:2', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
