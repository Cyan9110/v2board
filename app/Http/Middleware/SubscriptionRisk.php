<?php

namespace App\Http\Middleware;

use App\Services\RiskControlService;
use Closure;
use Illuminate\Http\Request;

class SubscriptionRisk
{
    public function handle(Request $request, Closure $next)
    {
        $client = app(Client::class);
        if (!config('risk.enabled')) {
            return $client->handle($request, $next);
        }

        $risk = app(RiskControlService::class);
        $rules = RiskControlService::settings();
        $decision = $risk->evaluate($request->ip(), $request->userAgent(), $rules);

        $checkRisk = function ($user) use ($risk, $decision, $rules) {
            if (!$risk->inspect($decision, $rules['mode'], $user->token ?? null, isset($user->id) ? (int)$user->id : null)) {
                abort(response('', 403)->header('Cache-Control', 'private, no-store'));
            }
        };
        if ($decision['block_only'] && $rules['mode'] !== 'observe') {
            $checkRisk(null);
        }
        return $client->handle($request, $next, $checkRisk);
    }
}
