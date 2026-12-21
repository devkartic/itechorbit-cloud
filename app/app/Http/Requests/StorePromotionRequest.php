<?php

namespace App\Http\Requests;

use App\Support\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePromotionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('platform.promotions.manage');
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'duration' => 'sometimes|in:once,recurring', 'duration_months' => 'nullable|integer|between:1,120',
            'name' => 'required|string|max:100', 'type' => 'required|in:percentage,fixed',
            'value' => [Rule::requiredIf($this->input('type') === 'percentage'), 'nullable', 'integer', 'min:1', 'max:100000000'],
            'amount' => [Rule::requiredIf($this->input('type') === 'fixed' && ! $this->filled('value')), ...MoneyAmount::rules(), 'gt:0'],
            'currency' => 'required_if:type,fixed|nullable|regex:/^[A-Z]{3}$/D',
            'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at',
            'max_redemptions' => 'required|integer|min:1|max:1000000', 'per_organization_limit' => 'required|integer|min:1|lte:max_redemptions',
            'is_active' => 'required|boolean', 'code' => 'required|regex:/^[A-Z0-9_-]{3,40}$/D|unique:promotion_codes,code',
            'organization_ids' => 'sometimes|array', 'organization_ids.*' => 'required|distinct|exists:organizations,id',
            'plan_ids' => 'required|array|min:1', 'plan_ids.*' => 'required|distinct|exists:plans,id',
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $input = $this->all();
            if ($this->input('type') === 'fixed' && array_key_exists('amount', $input) && array_key_exists('value', $input)) {
                $validator->errors()->add('amount', 'Provide the fixed discount amount only once.');
            }
            if ($this->input('type') === 'percentage') {
                if (array_key_exists('amount', $input)) {
                    $validator->errors()->add('amount', 'Use a percentage value for this discount type.');
                }
                if ((int) $this->input('value') > 100) {
                    $validator->errors()->add('value', 'Percentage cannot exceed 100.');
                }
            }
        }];
    }

    public function discountValue(): int
    {
        $data = $this->validated();

        return $data['type'] === 'fixed' && array_key_exists('amount', $data) ? MoneyAmount::toMinor((string) $data['amount']) : (int) $data['value'];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['amount.regex' => 'Enter a discount amount with up to two decimal places, such as 5 or 1.50.'];
    }
}
