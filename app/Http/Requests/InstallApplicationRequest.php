<?php

namespace App\Http\Requests;

use App\Services\CountryCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InstallApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'country_code' => ['required', 'string', 'size:3', 'uppercase', Rule::in(array_keys(CountryCatalog::all()))],
            'instance_name' => ['nullable', 'string', 'max:255'],
            'default_locale' => ['required', 'string', 'max:16', Rule::in(['en'])],
            'timezone' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! in_array($value, timezone_identifiers_list(), true)) {
                    $fail('Choose a valid timezone.');
                }
            }],
            'currency_code' => ['nullable', 'string', 'size:3', 'uppercase'],
            'fiscal_year_start_month' => ['nullable', 'integer', 'between:1,12'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'confirmed', 'min:8'],
        ];
    }
}
