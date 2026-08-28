<?php

namespace App\Http\Middleware;

use App\Models\AccountingRound;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PersistAccountingRound
{
    private const SESSION_KEY = 'health_financing.accounting_round_id';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        if ($request->query->has('round')) {
            $roundId = $request->query('round');

            if ($roundId === null || $roundId === '') {
                $request->session()->forget(self::SESSION_KEY);
                $request->query->remove('round');

                return $next($request);
            }

            $round = $this->openRound($roundId);

            if ($round === null) {
                $request->session()->forget(self::SESSION_KEY);
                $request->query->remove('round');

                return $next($request);
            }

            $request->session()->put(self::SESSION_KEY, $round->getKey());

            return $next($request);
        }

        $roundId = $request->session()->get(self::SESSION_KEY);
        $round = $this->openRound($roundId);

        if ($round === null) {
            $request->session()->forget(self::SESSION_KEY);

            return $next($request);
        }

        $request->query->set('round', (string) $round->getKey());

        return $next($request);
    }

    private function openRound(mixed $roundId): ?AccountingRound
    {
        if (! is_int($roundId) && ! (is_string($roundId) && ctype_digit($roundId))) {
            return null;
        }

        return AccountingRound::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->find((int) $roundId);
    }
}
