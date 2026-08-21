<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SourceSubmissionChannel;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSourceSubmissionRequest;
use App\Http\Resources\SourceSubmissionResource;
use App\Services\SourceSubmissionService;
use Illuminate\Http\JsonResponse;

class SourceSubmissionController extends Controller
{
    public function __construct(private readonly SourceSubmissionService $submissionService) {}

    public function __invoke(StoreSourceSubmissionRequest $request): JsonResponse
    {
        $submission = $this->submissionService->create($request->user(), [
            ...$request->validated(),
            'channel' => SourceSubmissionChannel::Api->value,
            'country_code' => config('health_financing.instance.country_code'),
        ]);

        return (new SourceSubmissionResource($submission->load('stagedSource')))
            ->response()
            ->setStatusCode(201);
    }
}
