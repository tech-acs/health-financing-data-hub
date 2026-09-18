<?php

namespace App\Http\Middleware;

use App\Models\AccountingRound;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveAccountingRound
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $roundId = $request->session()->get(PersistAccountingRound::SESSION_KEY);
        $hasActiveRound = AccountingRound::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->whereKey($roundId)
            ->exists();

        if (! $hasActiveRound) {
            return redirect()->route('workspace.sha.rounds')->with('warning', 'Select an active accounting round before entering this statistical workflow.');
        }

        return $next($request);
    }
}
