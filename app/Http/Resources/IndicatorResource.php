<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class IndicatorResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->resource['code'],
            'title' => $this->resource['title'],
            'domain' => $this->resource['domain'],
            'period' => $this->resource['period'],
            'geography' => $this->resource['geography'],
            'geography_id' => $this->resource['geography_id'],
            'geography_name' => $this->resource['geography_name'],
            'geography_level' => $this->resource['geography_level'],
            'disease' => $this->resource['disease_code'],
            'disease_classification_version' => $this->resource['disease_classification_version'],
            'value' => $this->resource['value'],
            'unit' => $this->resource['unit'],
            'data_type' => $this->resource['data_type'],
            'quality' => $this->resource['quality'],
            'limitations' => $this->resource['limitations'],
            'lineage' => $this->resource['lineage'],
            'release' => [
                'id' => $this->resource['release_id'],
                'version' => $this->resource['release'],
                'reference_period' => $this->resource['release_reference_period'],
            ],
        ];
    }
}
