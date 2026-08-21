<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SourceSubmissionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'submission_id' => $this->resource->submission_id,
            'country_code' => $this->resource->country_code,
            'channel' => $this->resource->channel->value,
            'status' => $this->resource->status->value,
            'checksum' => $this->resource->checksum,
            'findings' => $this->resource->findings,
            'staged_source_id' => $this->resource->stagedSource?->staged_source_id,
            'submitted_at' => $this->resource->submitted_at?->toAtomString(),
        ];
    }
}
