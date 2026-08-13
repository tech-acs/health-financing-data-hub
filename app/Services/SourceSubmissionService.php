<?php

namespace App\Services;

use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceSubmission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SourceSubmissionService
{
    public function __construct(private readonly SourceAuthorizationGrantService $grantService) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, array $attributes, ?UploadedFile $file = null): SourceSubmission
    {
        Gate::forUser($actor)->authorize('create', SourceSubmission::class);

        $validated = Validator::make($attributes, [
            'channel' => ['required', Rule::enum(SourceSubmissionChannel::class)],
            'grant_id' => ['required', 'integer'],
            'publisher' => ['required', 'string', 'max:255'],
            'source_name' => ['required', 'string', 'max:255'],
            'source_system' => ['required', 'string', 'max:255'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'period_type' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'grain' => ['required', 'string', 'max:100'],
            'format' => ['required', 'string', 'max:100'],
            'units' => ['required', 'string', 'max:100'],
            'currency_basis' => ['required', 'string', 'max:100'],
            'vintage' => ['required', 'string', 'max:100'],
            'extracted_at' => ['required', 'date'],
            'contact' => ['required', 'string', 'max:255'],
            'provenance_uri' => ['required', 'url', 'max:2048'],
            'external_reference' => ['nullable', 'url', 'max:2048'],
        ])->validate();
        $channel = SourceSubmissionChannel::from($validated['channel']);

        if ($channel === SourceSubmissionChannel::File && $file === null) {
            throw ValidationException::withMessages(['file' => 'A source file is required for file submissions.']);
        }

        if ($file !== null) {
            Validator::make(['file' => $file], [
                'file' => [
                    'required', 'file', 'max:102400',
                    'mimetypes:text/plain,text/csv,application/json,application/pdf,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/octet-stream',
                ],
            ])->validate();
        }

        if ($channel !== SourceSubmissionChannel::File && $file !== null) {
            throw ValidationException::withMessages(['file' => 'Files are only accepted for file submissions.']);
        }

        if ($channel === SourceSubmissionChannel::ExternalReference && ! filled($validated['external_reference'] ?? null)) {
            throw ValidationException::withMessages(['external_reference' => 'A labelled external reference is required.']);
        }

        $grant = null;
        foreach ($validated['concepts'] as $concept) {
            $authorizedGrant = $this->grantService->authorizeForStaging($actor, [
                'grant_id' => $validated['grant_id'],
                'concept' => $concept,
                'period' => $validated['period'],
                'geography' => $validated['geography'],
            ]);
            $grant ??= $authorizedGrant;
        }

        $storedPath = $file?->store('source-submissions');
        $checksum = $file !== null
            ? (hash_file('sha256', $file->getRealPath()) ?: null)
            : hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR));

        try {
            $submission = DB::transaction(function () use ($actor, $channel, $validated, $grant, $file, $storedPath, $checksum): SourceSubmission {
                return SourceSubmission::create([
                    'submission_id' => (string) Str::uuid(),
                    'source_authorization_grant_id' => $grant->id,
                    'source_owner_id' => $grant->source_owner_id,
                    'submitted_by_user_id' => $actor->id,
                    'country_code' => config('health_financing.instance.country_code'),
                    'channel' => $channel,
                    'status' => SourceSubmissionStatus::Staged,
                    'publisher' => $validated['publisher'],
                    'source_name' => $validated['source_name'],
                    'source_system' => $validated['source_system'],
                    'concepts' => $validated['concepts'],
                    'period' => $validated['period'],
                    'period_type' => $validated['period_type'],
                    'geography' => $validated['geography'],
                    'grain' => $validated['grain'],
                    'format' => $validated['format'],
                    'units' => $validated['units'],
                    'currency_basis' => $validated['currency_basis'],
                    'vintage' => $validated['vintage'],
                    'extracted_at' => $validated['extracted_at'],
                    'submitted_at' => now(),
                    'contact' => $validated['contact'],
                    'provenance_uri' => $validated['provenance_uri'],
                    'external_reference' => $validated['external_reference'] ?? null,
                    'file_path' => $storedPath,
                    'original_filename' => $file?->getClientOriginalName(),
                    'checksum' => $checksum,
                    'findings' => [],
                ]);
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::delete($storedPath);
            }

            throw $exception;
        }

        return $submission;
    }
}
