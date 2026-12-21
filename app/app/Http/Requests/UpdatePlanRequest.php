<?php

namespace App\Http\Requests;

use App\Support\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class UpdatePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('platform.plans.manage');
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('currency') === null || (is_string($this->input('currency')) && trim($this->input('currency')) === '')) {
            $this->merge(['currency' => 'USD']);
        }
    }

    /** @return array<string,string|list<string>> */
    public function rules(): array
    {
        return [
            'yearly_price_amount' => MoneyAmount::rules(),
            'yearly_price_minor' => 'nullable|integer|between:0,100000000',
            'monthly_responses' => 'required|integer|between:0,100000000',
            'indexed_pages' => 'required|integer|between:0,1000000',
            'price_amount' => MoneyAmount::rules(),
            'price_minor' => 'nullable|integer|between:0,100000000',
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'is_active' => 'required|boolean',
            'is_public' => 'required|boolean',
            'is_purchasable' => 'required|boolean',
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $input = $this->all();
            if (array_key_exists('yearly_price_amount', $input) && array_key_exists('yearly_price_minor', $input)) {
                $validator->errors()->add('yearly_price_amount', 'Provide the yearly price only once.');
            }
            if (array_key_exists('price_amount', $input) && array_key_exists('price_minor', $input)) {
                $validator->errors()->add('price_amount', 'Provide the monthly price only once.');
            }
        }];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'price_amount.regex' => 'Enter a monthly price with no more than two decimal places, such as 100.50.',
            'price_amount.numeric' => 'Enter a valid monthly price, such as 100.50.',
            'price_amount.min' => 'The monthly price cannot be negative.',
            'price_amount.max' => 'The monthly price cannot exceed 1,000,000.00.',
            'currency.regex' => 'Enter a three-letter uppercase currency code, such as USD.',
        ];
    }

    public function priceMinor(): ?int
    {
        $data = $this->validated();
        if (array_key_exists('price_amount', $data)) {
            if ($data['price_amount'] === null) {
                return null;
            }

            return MoneyAmount::toMinor((string) $data['price_amount']);

        }

        return isset($data['price_minor']) ? (int) $data['price_minor'] : null;
    }

    public function yearlyPriceMinor(): ?int
    {
        $data = $this->validated();

        return array_key_exists('yearly_price_amount', $data) ? ($data['yearly_price_amount'] === null ? null : MoneyAmount::toMinor((string) $data['yearly_price_amount'])) : (isset($data['yearly_price_minor']) ? (int) $data['yearly_price_minor'] : null);
    }
}
