<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RoleDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string,string|list<string>> */
    public function rules(): array
    {
        return ['key' => ['required', 'regex:/^[a-z][a-z0-9_]{2,15}$/D'], 'name' => 'required|string|max:80', 'description' => 'nullable|string|max:500', 'rank' => 'required|integer|between:1,1000000'];
    }
}
