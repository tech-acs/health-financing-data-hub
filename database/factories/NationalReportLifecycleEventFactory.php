<?php

namespace Database\Factories;

use App\Models\NationalReportArtifact;
use App\Models\NationalReportLifecycleEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NationalReportLifecycleEvent>
 */
class NationalReportLifecycleEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['national_report_artifact_id' => NationalReportArtifact::factory(), 'actor_user_id' => User::factory(), 'country_code' => config('health_financing.instance.country_code'), 'from_status' => 'DRAFT', 'to_status' => 'REVIEW', 'reason' => null, 'affected_scope' => ['country_code' => config('health_financing.instance.country_code'), 'report_type' => 'national'], 'replacement_artifact_id' => null, 'effective_at' => now()];
    }
}
