<?php

namespace Database\Factories;

use App\Models\NationalReportTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NationalReportTemplate>
 */
class NationalReportTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'template_id' => (string) fake()->uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'name' => 'National report',
            'version' => 'v1',
            'chapters' => [
                ['type' => 'executive-summary', 'title' => 'Executive summary', 'blocks' => [['type' => 'narrative', 'content' => 'Summary.'], ['type' => 'data', 'query' => 'dashboard.kpi']]],
                ['type' => 'methodology', 'title' => 'Methodology', 'blocks' => [['type' => 'narrative', 'content' => 'Methods.']]],
                ['type' => 'policy-analysis', 'title' => 'Policy analysis', 'blocks' => [['type' => 'narrative', 'content' => 'Analysis.']]],
                ['type' => 'approved-data', 'title' => 'Approved data', 'blocks' => [['type' => 'data', 'query' => 'matrix.hc_hp']]],
            ],
            'annex_configuration' => [['matrix' => 'hc_hp', 'order' => 1, 'hierarchy_depth' => 99, 'valuation' => 'local', 'notes' => '']],
            'status' => 'DRAFT',
            'created_by_user_id' => User::factory(),
            'supersedes_id' => null,
            'activated_at' => null,
        ];
    }
}
