<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoleDelegationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->is_instance_admin === true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'target_user_id' => [
                'required',
                Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code')),
            ],
            'reason' => ['required', 'string', 'max:2000'],
            'release_context' => ['nullable', 'string', 'max:255'],
        ];
    }
}
