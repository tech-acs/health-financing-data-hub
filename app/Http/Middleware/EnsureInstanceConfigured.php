<?php

namespace App\Http\Middleware;

use App\Services\InstanceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInstanceConfigured
{
    public function __construct(private readonly InstanceContext $instanceContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('installation.*')) {
            return $next($request);
        }

        $instance = $this->instanceContext->hydrateConfig();

        if ($instance === null) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'The application has not been installed.'], 503);
            }

            return redirect()->route('installation.create');
        }

        return $next($request);
    }
}
