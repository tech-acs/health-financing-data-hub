<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductContractRequest;
use Illuminate\Http\JsonResponse;

class ProductContractController extends Controller
{
    public function __invoke(ProductContractRequest $request): JsonResponse
    {
        $instance = config('health_financing.instance');
        $instance['country_code'] = $request->validated('country');

        return response()->json([
            'contract_version' => '1.0',
            'instance' => $instance,
            'health' => config('health_financing.health'),
            'seams' => config('health_financing.seams'),
        ]);
    }
}
