<?php

namespace App\Http\Requests;

use App\Models\SourceSubmission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSourceSubmissionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', SourceSubmission::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'grant_id' => ['required', 'integer'],
            'publisher' => ['required', 'string', 'max:255'],
            'source_name' => ['required', 'string', 'max:255'],
            'source_system' => ['required', 'string', 'max:255'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['required', 'string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'period_type' => ['required', Rule::in(config('health_financing.source_submission.period_types'))],
            'geography' => ['required', 'string', 'max:100'],
            'grain' => ['required', 'string', 'max:100'],
            'format' => ['required', Rule::in(config('health_financing.source_submission.formats'))],
            'units' => ['required', Rule::in(config('health_financing.source_submission.units'))],
            'currency_basis' => ['required', Rule::in(config('health_financing.source_submission.currency_bases'))],
            'vintage' => ['required', 'string', 'max:100'],
            'extracted_at' => ['required', 'date'],
            'contact' => ['required', 'string', 'max:255'],
            'provenance_uri' => ['required', 'url', 'max:2048'],
            'payload' => ['required', 'string', 'max:104857600'],
            'corrects_submission_id' => ['nullable', 'integer'],
        ];
    }
}
