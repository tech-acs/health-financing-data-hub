<?php

namespace App\Services;

use App\Enums\GeographyLevel;
use App\Models\Geography;
use Illuminate\Validation\ValidationException;

class GeographyScopeResolver
{
    public function assertCovered(string $boundaryCode, string $recordCode): Geography
    {
        $boundary = $this->find($boundaryCode);
        $record = $this->find($recordCode);
        $current = $record;
        while ($current->code !== $boundary->code && $current->parent_id !== null) {
            $current = $current->parent()->firstOrFail();
        }
        $recordLevel = $record->getAttribute('level');
        $recordLevel = $recordLevel instanceof GeographyLevel ? $recordLevel : GeographyLevel::from((string) $recordLevel);
        $boundaryLevel = $boundary->getAttribute('level');
        $boundaryLevel = $boundaryLevel instanceof GeographyLevel ? $boundaryLevel : GeographyLevel::from((string) $boundaryLevel);
        if ($current->code !== $boundary->code || $recordLevel->rank() < $boundaryLevel->rank()) {
            throw ValidationException::withMessages(['payload' => "Record geography [{$recordCode}] is outside the submission geography [{$boundaryCode}]."]);
        }

        return $record;
    }

    public function ancestorAtLevel(string $code, GeographyLevel $targetLevel): Geography
    {
        $geography = $this->find($code);
        $geographyLevel = $geography->getAttribute('level');
        $geographyLevel = $geographyLevel instanceof GeographyLevel ? $geographyLevel : GeographyLevel::from((string) $geographyLevel);
        if ($geographyLevel->rank() < $targetLevel->rank()) {
            throw ValidationException::withMessages(['pipeline' => "Geography [{$code}] cannot be aggregated to [{$targetLevel->value}]."]);
        }
        $currentLevel = $geography->getAttribute('level');
        while (($currentLevel instanceof GeographyLevel ? $currentLevel : GeographyLevel::from((string) $currentLevel)) !== $targetLevel) {
            $geography = $geography->parent()->firstOrFail();
            $currentLevel = $geography->getAttribute('level');
        }

        return $geography;
    }

    private function find(string $code): Geography
    {
        $geography = Geography::query()->where('country_code', config('health_financing.instance.country_code'))->where('is_active', true)->where('code', $code)->first();
        if ($geography === null) {
            throw ValidationException::withMessages(['payload' => "Geography [{$code}] is not in the active catalogue."]);
        }

        return $geography;
    }
}
