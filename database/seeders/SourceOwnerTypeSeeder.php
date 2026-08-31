<?php

namespace Database\Seeders;

use App\Models\SourceOwnerType;
use Illuminate\Database\Seeder;

class SourceOwnerTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['name' => 'Government ministry', 'description' => 'A national or subnational government ministry.'],
            ['name' => 'Government agency', 'description' => 'A government authority, institute, or agency.'],
            ['name' => 'Development partner', 'description' => 'A bilateral, multilateral, or development-financing partner.'],
            ['name' => 'External reference', 'description' => 'An external research, publication, or reference source.'],
        ] as $type) {
            $record = SourceOwnerType::query()->firstOrNew(['name' => $type['name']]);
            $record->fill($type);
            $record->is_active ??= true;
            $record->save();
        }
    }
}
