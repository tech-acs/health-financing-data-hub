<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApprovalCheckRequest;
use App\Services\ApprovalService;
use Illuminate\Http\JsonResponse;

class ApprovalController extends Controller
{
    public function __construct(private ApprovalService $approvalService) {}

    public function check(ApprovalCheckRequest $request): JsonResponse
    {
        return response()->json($this->approvalService->check($request->user(), $request->validated()));
    }
}
