<?php

namespace Database\Factories;

use App\Models\IchaClassification;
use App\Models\ShaAccountRow;
use App\Models\ShaAccountRowDimension;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShaAccountRowDimension>
 */
class ShaAccountRowDimensionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $classification = IchaClassification::query()
            ->where('verification_status', 'VERIFIED')
            ->whereHas('codes', fn ($query) => $query->where('is_selectable', true))
            ->inRandomOrder()
            ->firstOrFail();

        return [
            'sha_account_row_id' => ShaAccountRow::factory(),
            'icha_classification_id' => $classification->id,
            'icha_code_id' => $classification->codes()->where('is_selectable', true)->inRandomOrder()->firstOrFail()->id,
        ];
    }
}
