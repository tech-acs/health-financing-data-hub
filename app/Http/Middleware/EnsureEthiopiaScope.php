<?php

namespace App\Http\Middleware;

use App\Models\AccessDecision;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEthiopiaScope
{
    private const DECISION_ALLOWED = 'allowed';

    private const DECISION_DENIED = 'denied';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $countryCode = config('health_financing.instance.country_code');

        if ($user?->country_code === null) {
            $this->recordAccessDecision($request, $user?->id, null, self::DECISION_DENIED, 'country_scope_missing');

            abort(403);
        }

        if ($user->country_code !== $countryCode) {
            $this->recordAccessDecision($request, $user->id, $user->country_code, self::DECISION_DENIED, 'country_not_authorized');

            abort(403);
        }

        if ($request->hasSession() && $request->session()->has('country_scope') && $request->session()->get('country_scope') !== $countryCode) {
            $this->recordAccessDecision($request, $user->id, $user->country_code, self::DECISION_DENIED, 'country_scope_mismatch');

            abort(403);
        }

        if ($request->hasSession()) {
            $request->session()->put('country_scope', $countryCode);
        }
        $this->recordAccessDecision($request, $user->id, $countryCode, self::DECISION_ALLOWED, null);

        return $next($request);
    }

    private function recordAccessDecision(
        Request $request,
        ?int $userId,
        ?string $countryCode,
        string $decision,
        ?string $reason,
    ): void {
        AccessDecision::create([
            'user_id' => $userId,
            'country_code' => $countryCode,
            'decision' => $decision,
            'reason' => $reason,
            'path' => $request->path(),
            'method' => $request->method(),
            'request_id' => $request->header('X-Request-ID'),
        ]);
    }
}
