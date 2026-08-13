<?php

namespace Database\Factories;

use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\SourceSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceSubmission>
 */
class SourceSubmissionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'submission_id' => (string) Str::uuid(),
            'source_authorization_grant_id' => SourceAuthorizationGrant::factory(),
            'source_owner_id' => SourceOwner::factory(),
            'submitted_by_user_id' => User::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'channel' => SourceSubmissionChannel::File,
            'status' => SourceSubmissionStatus::Staged,
            'publisher' => 'Ministry of Health',
            'source_name' => 'Ethiopia health financing source',
            'source_system' => 'IFMIS',
            'concepts' => ['total_health_expenditure'],
            'period' => '2024',
            'period_type' => 'calendar_year',
            'geography' => 'national',
            'grain' => 'national_total',
            'format' => 'CSV',
            'units' => 'ETB',
            'currency_basis' => 'current_local_currency',
            'vintage' => '2024 release',
            'extracted_at' => now()->subDay(),
            'submitted_at' => now(),
            'contact' => 'health-financing@example.test',
            'provenance_uri' => 'https://example.test/source',
            'external_reference' => null,
            'file_path' => 'source-submissions/example.csv',
            'original_filename' => 'example.csv',
            'checksum' => hash('sha256', 'example'),
            'findings' => [],
        ];
    }
}
