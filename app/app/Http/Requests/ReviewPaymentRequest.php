<?php

namespace App\Http\Requests;

use App\Models\PurchaseRequest;
use App\Support\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReviewPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('platform.payments.verify');
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $purchase = PurchaseRequest::findOrFail($this->route('purchase'));
        $zeroUpgrade = ($purchase->billing_snapshot['monthly_upgrade'] ?? false) && $purchase->total_minor === 0;

        return [
            'decision' => 'required|in:approved,rejected,information_required,under_review',
            'reason' => 'required|string|min:10|max:500',
            'method' => 'nullable|string|max:40',
            'external_identity' => 'nullable|string|max:160',
            'amount' => [Rule::requiredIf($this->input('decision') === 'approved' && ! $zeroUpgrade && ! $this->filled('amount_minor')), ...MoneyAmount::rules()],
            'amount_minor' => 'nullable|integer|min:0',
            'currency' => 'nullable|regex:/^[A-Z]{3}$/D',
            'trusted_source_confirmed' => $zeroUpgrade ? 'nullable|boolean' : 'exclude_unless:decision,approved|required|accepted',
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $input = $this->all();
            if (array_key_exists('amount', $input) && array_key_exists('amount_minor', $input)) {
                $validator->errors()->add('amount', 'Provide the verified amount only once.');
            }
        }];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['amount.regex' => 'Enter an amount with up to two decimal places, such as 5 or 1.50.', 'amount.max' => 'The verified amount cannot exceed 1,000,000.00.'];
    }

    public function amountMinor(): ?int
    {
        $data = $this->validated();

        return array_key_exists('amount', $data) ? ($data['amount'] === null ? null : MoneyAmount::toMinor((string) $data['amount'])) : (isset($data['amount_minor']) ? (int) $data['amount_minor'] : null);
    }
}
