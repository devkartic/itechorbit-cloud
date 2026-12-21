<?php

namespace App\Http\Requests;

use App\Management\Resources;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManagementListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $definition = Resources::get((string) $this->route('resource'));

        return [
            'search' => 'nullable|string|max:100',
            'state' => ['nullable', Rule::in($definition['states'])],
            'role' => 'nullable|integer|min:1',
            'organization_id' => 'nullable|ulid',
            'chatbot_id' => 'nullable|ulid',
            'kind' => ['nullable', Rule::in(['text', 'faq', 'pdf', 'website'])],
            'event' => 'nullable|string|max:100',
            'actor_id' => 'nullable|integer|min:1',
            'read' => ['nullable', Rule::in(['read', 'unread'])],
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
            'sort' => ['nullable', Rule::in(['id', 'name', 'email', 'title', 'code', 'rank', 'created_at', 'updated_at', 'starts_at', 'ends_at', 'expires_at', 'period_end'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', Rule::in([25, 50, 100])],
            'page' => 'nullable|integer|min:1',
        ];
    }
}
