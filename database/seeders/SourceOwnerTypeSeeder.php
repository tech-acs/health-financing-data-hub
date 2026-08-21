<?php

namespace Database\Seeders;

use App\Models\SourceOwnerType;
use Illuminate\Database\Seeder;

class SourceOwnerTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['code' => 'government_ministry', 'name' => 'Government ministry', 'description' => 'A national or subnational government ministry.', 'sort_order' => 10],
            ['code' => 'government_agency', 'name' => 'Government agency', 'description' => 'A government authority, institute, or agency.', 'sort_order' => 20],
            ['code' => 'development_partner', 'name' => 'Development partner', 'description' => 'A bilateral, multilateral, or development-financing partner.', 'sort_order' => 30],
            ['code' => 'external_reference', 'name' => 'External reference', 'description' => 'An external research, publication, or reference source.', 'sort_order' => 40],
        ] as $type) {
            $record = SourceOwnerType::query()->firstOrNew(['code' => $type['code']]);
            $record->fill($type);
            $record->is_active ??= true;
            $record->save();
        }
    }
}
