<?php

namespace App\Http\Middleware;

use App\Services\RiskControlService;
use App\Services\SubscribeIpBuffer;
use Symfony\Component\HttpFoundation\Response;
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

    public function terminate(Request $request, Response $response): void
    {
        $delivery = $request->attributes->get('subscription_delivery');
        if (!$delivery || $response->getStatusCode() !== 200 || !$request->isMethod('GET')) return;
        $request->attributes->remove('subscription_delivery');
        try {
            $body = $response->getContent();
            if (!is_string($body) || trim($body) === '') return;
            [$uid, $protocol] = $delivery;
            if ($protocol === 'Shadowsocks' && empty(json_decode($body, true)['servers'])) return;
            $ip = RiskControlService::normalizeIp($request->ip());
            if (!$ip) return;
            app(SubscribeIpBuffer::class)->record($uid, $ip, $request->userAgent() ?? '', $protocol, time(), $delivery[2] ?? null);
        } catch (\Throwable $error) {
            logger()->warning('订阅 IP 缓冲失败', ['error' => get_class($error)]);
        }
    }
}
