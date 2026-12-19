<?php

namespace App\Http\Requests\Api\V1\PenaltyRule;

use App\Models\PenaltyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePenaltyRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'minimum_amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'maximum_amount' => ['nullable', 'numeric', 'gt:minimum_amount'],
            'penalty_type' => ['sometimes', 'required', 'string', Rule::in(PenaltyRule::TYPES)],
            'penalty_value' => ['sometimes', 'required', 'numeric', 'min:0', Rule::when($this->isPercentage(), ['max:100'])],
            'penalty_base' => [Rule::requiredIf(fn () => $this->isPercentage()), 'nullable', 'string', Rule::in(PenaltyRule::BASES)],
            'max_penalty_amount' => ['nullable', 'numeric', 'gt:0'],
            'application_frequency' => ['sometimes', 'required', 'string', Rule::in(['once', 'daily', 'weekly', 'monthly'])],
            'status' => ['sometimes', 'required', 'string', Rule::in(['active', 'inactive'])],
        ];
    }

    /**
     * True when the rule is (or, on update, stays) a percentage rule.
     */
    private function isPercentage(): bool
    {
        $type = $this->input('penalty_type');

        if ($type === null && $this->route('rule') instanceof PenaltyRule) {
            $type = $this->route('rule')->penalty_type;
        }

        return $type === 'percentage';
    }
}
