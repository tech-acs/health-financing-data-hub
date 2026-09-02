<?php

namespace App\Http\Middleware;

use App\Services\PresentationModuleService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePresentationModuleAccess
{
    public function __construct(private readonly PresentationModuleService $modules) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        if (! $this->modules->canAccess($request, $module)) {
            if (! $request->user()) {
                return redirect()->guest(route('login'));
            }

            abort(403);
        }

        return $next($request);
    }
}
