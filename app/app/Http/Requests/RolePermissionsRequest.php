<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RolePermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string,string|list<string>> */
    public function rules(): array
    {
        return ['permissions' => 'present|array', 'permissions.*' => 'required|string|distinct', 'delegable_permissions' => 'sometimes|array', 'delegable_permissions.*' => 'required|string|distinct'];
    }
}
