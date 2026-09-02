<?php

namespace Database\Seeders;

use App\Services\PresentationModuleService;
use Illuminate\Database\Seeder;

class PresentationModuleSeeder extends Seeder
{
    public function run(PresentationModuleService $service): void
    {
        $service->ensureDefaults();
    }
}
