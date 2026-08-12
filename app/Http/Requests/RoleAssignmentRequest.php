<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoleAssignmentRequest extends FormRequest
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
            'role' => ['required', Rule::in(array_keys(config('health_financing.roles')))],
            'actions' => ['required', 'array', 'min:1'],
            'actions.*' => ['string', Rule::in(config('health_financing.roles.approver.actions'))],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
            'reason' => ['required', 'string', 'max:2000'],
            'release_context' => ['nullable', 'string', 'max:255'],
        ];
    }
}
