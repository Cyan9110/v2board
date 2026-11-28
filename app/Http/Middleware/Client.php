<?php

namespace App\Http\Middleware;

use Closure;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Client
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next, ?Closure $beforeConsume = null)
    {
        try {
            [$user, $oneTimeToken] = $this->resolve($request);
        } catch (HttpException $exception) {
            if ($beforeConsume) {
                $beforeConsume(null);
            }
            throw $exception;
        }

        if ($beforeConsume) {
            $beforeConsume($user);
        }
        if ($oneTimeToken !== null) {
            $key = "otpn_{$oneTimeToken}";
            Cache::lock("consume:{$key}", 10)->block(2, function () use ($key, $oneTimeToken, $user) {
                if (!Cache::forget($key)) {
                    abort(403, 'token is error');
                }
                $reverseKey = "otp_{$user->token}";
                if (Cache::get($reverseKey) === $oneTimeToken) {
                    Cache::forget($reverseKey);
                }
            });
        }

        $request->merge(['user' => $user]);
        return $next($request);
    }

    private function resolve($request): array
    {
        $token = $request->query('vc');
        if (!is_string($token) || $token === '') {
            abort(403, 'token is null');
        }
        $submethod = (int)config('v2board.show_subscribe_method', 0);
        $oneTimeToken = null;
        switch ($submethod) {
            case 0:
                break;
            case 1:
                $oneTimeToken = $token;
                $token = Cache::get("otpn_{$oneTimeToken}");
                break;
            case 2:
                $usertoken = Cache::get("totp_{$token}");
                if (!$usertoken) {
                    $timestep = (int)config('v2board.show_subscribe_expire', 5) * 60;
                    $counter = floor(time() / $timestep);
                    $counterBytes = pack('N*', 0) . pack('N*', $counter);
                    $idhash = Helper::base64DecodeUrlSafe($token);
                    if (strpos($idhash, ':') === false) {
                        abort(403, 'token is error');
                    }
                    $parts = explode(':', $idhash, 2);
                    [$userid, $clienthash] = $parts;
                    if (!$userid || !$clienthash) {
                        abort(403, 'token is error');
                    }
                    $user = User::where('id', $userid)->select('token')->first();
                    if (!$user) {
                        abort(403, 'token is error');
                    }
                    $usertoken = $user->token;
                    $hash = hash_hmac('sha1', $counterBytes, $usertoken, false);
                    if ($clienthash !== $hash) {
                        abort(403, 'token is error');
                    }
                    Cache::put("totp_{$token}", $usertoken, $timestep);
                }
                $token = $usertoken;
                break;
            default:
                break;
        }
        if (!is_string($token) || strlen($token) < 32) {
            abort(403, 'token is error');
        }
        $user = User::where('token', $token)->first();
        if (!$user) {
            abort(403, 'token is error');
        }
        return [$user, $oneTimeToken];
    }
}
