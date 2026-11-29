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

        return $client->handle($request, $next, function ($user) use ($risk, $decision, $rules) {
            $status = $risk->rejectionStatus(
                $decision, $rules['mode'], $user->token ?? null, isset($user->id) ? (int)$user->id : null
            );
            if ($status !== null) {
                abort(response('', $status)->header('Cache-Control', 'private, no-store'));
            }
        });
    }
}
