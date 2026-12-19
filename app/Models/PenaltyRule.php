<?php

namespace App\Models;

use App\Models\Concerns\BusinessConfiguration;
use Database\Factories\PenaltyRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'business_id',
    'minimum_amount',
    'maximum_amount',
    'penalty_type',
    'penalty_value',
    'penalty_base',
    'max_penalty_amount',
    'application_frequency',
    'status',
])]
class PenaltyRule extends Model
{
    public const TYPES = ['fixed', 'percentage'];

    /**
     * What a percentage rule is taken from:
     *  installment_amount      the overdue installment's full amount
     *  installment_outstanding what is still unpaid on that installment
     *  principal               the loan's original principal
     *  loan_outstanding        everything still unpaid on the loan
     */
    public const BASES = ['installment_amount', 'installment_outstanding', 'principal', 'loan_outstanding'];

    /** @use HasFactory<PenaltyRuleFactory> */
    use BusinessConfiguration, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'minimum_amount' => 'decimal:2',
            'maximum_amount' => 'decimal:2',
            'penalty_value' => 'decimal:2',
            'max_penalty_amount' => 'decimal:2',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }
}
