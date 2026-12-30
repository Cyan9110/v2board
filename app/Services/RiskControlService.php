<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RiskControlService
{
    public const UA_FIELDS = ['block_only', 'scan', 'browser', 'allow_excluded', 'allow', 'idc_exempt', 'block', 'observe'];

    public static function active()
    {
        return DB::table('v2_risk_ban')->whereNull('released_at')->where(function ($query) {
            $query->where('dynamic', true)->orWhere('expires_at', '>', time());
        });
    }

    public static function blocked(string $type, string $target): bool
    {
        return self::active()->where(['type' => $type, 'target' => $target])->exists();
    }

    public static function settings(): array
    {
        $json = DB::table('v2_risk_settings')->where('key', 'rules')->value('value');
        $saved = json_decode($json ?? '{}', true);
        $saved = is_array($saved) ? $saved : [];
        $rules = [
            'mode' => $saved['mode'] ?? 'observe',
            'allowlist_only' => $saved['allowlist_only'] ?? false,
            'ip_allow' => (string)($saved['ip_allow'] ?? ''),
        ];
        foreach (self::UA_FIELDS as $field) {
            $rules[$field] = (string)($saved[$field] ?? '');
        }
        return $rules;
    }

    public static function tokenKey(string $token): string
    {
        return hash('sha256', strtolower($token));
    }

    public static function normalizeIp(?string $ip): ?string
    {
        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        $packed = inet_pton($ip);
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }
        return inet_ntop($packed);
    }

    public static function ipList(string $value): array
    {
        $ips = [];
        foreach (preg_split('/\R/', $value) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#') {
                $ip = self::normalizeIp($line);
                if ($ip !== null) {
                    $ips[$ip] = $ip;
                }
            }
        }
        return array_values($ips);
    }

    public static function mmdbStatus(): string
    {
        if (!class_exists(\MaxMind\Db\Reader::class)) {
            // Keep the fallback reader separate from the replaceable database files.
            $dir = resource_path('maxmind-db/src/MaxMind/Db');
            $files = ['Reader/InvalidDatabaseException', 'Reader/UnsupportedPlatformException',
                'Reader/Util', 'Reader/Metadata', 'Reader/Decoder', 'Reader'];
            foreach ($files as $file) {
                if (!is_readable("$dir/$file.php")) return 'reader_missing';
            }
            foreach ($files as $file) {
                $class = 'MaxMind\\Db\\' . str_replace('/', '\\', $file);
                if (!class_exists($class, false)) require_once "$dir/$file.php";
            }
            if (!class_exists(\MaxMind\Db\Reader::class)) {
                return 'reader_missing';
            }
        }
        $path = config('risk.mmdb');
        return is_file($path) && is_readable($path) ? 'readable' : 'file_unreadable';
    }

    public function evaluate(?string $ip, ?string $ua, array $rules): array
    {
        $ip = self::normalizeIp($ip);
        $ua = $ua ?? '';
        $trusted = $ip !== null && in_array($ip, self::ipList($rules['ip_allow']), true);
        if (self::matches($ua, $rules['block_only'])) {
            return [
                'ip' => $ip, 'trusted' => $trusted, 'block_only' => true, 'class' => null, 'observe' => false,
                'asn' => null, 'idc' => false, 'idc_exempt' => false,
                'action' => 'block', 'delta' => 0, 'retry_penalty' => 0,
            ];
        }
        $allowed = self::matches($ua, $rules['allow']) && !self::matches($ua, $rules['allow_excluded']);

        $class = null;
        if (self::matches($ua, $rules['scan'])) {
            $class = 'scan';
        } elseif (self::matches($ua, $rules['browser'])) {
            $class = 'browser';
        } elseif (self::matches($ua, $rules['block'])) {
            $class = 'normal';
        }
        $observe = $class === null && self::matches($ua, $rules['observe']);
        if ($class === null && !$observe && !$allowed && $rules['allowlist_only']) {
            $class = 'normal';
        }

        $asn = $ip && !$trusted ? $this->asnName($ip) : null;
        $idc = preg_match('/DataCenter|Cloud|Alibaba|Hosting|Server|Provider/i', $asn ?? '') === 1;
        $exempt = $idc && self::matches($ua, $rules['idc_exempt']);
        $base = ['scan' => 80, 'browser' => 20, 'normal' => 40][$class] ?? 0;
        $idcPenalty = $idc && !$exempt ? 15 : 0;
        $bonus = $class === null && !$observe && $allowed && !$idc ? 10 : 0;

        return [
            'ip' => $ip, 'trusted' => $trusted, 'block_only' => false, 'class' => $class, 'observe' => $observe,
            'asn' => $asn, 'idc' => $idc, 'idc_exempt' => $exempt,
            'action' => $class !== null ? 'block' : ($observe ? 'observe' : 'allow'),
            'delta' => $trusted ? 0 : $bonus - $base - $idcPenalty,
            'retry_penalty' => $trusted || ($class === null && $allowed) ? 0 : -($base ?: 40) - $idcPenalty,
        ];
    }

    public function rejectionStatus(array $decision, string $mode, ?string $token, ?int $userId): ?int
    {
        if ($decision['block_only'] && $mode === 'observe') {
            Log::info('Subscription block-only UA observation', ['ip' => $decision['ip']]);
        }
        $ip = $decision['ip'];
        if ($ip === null) {
            return $mode === 'observe' ? null : 403;
        }
        $target = $token !== null && $userId !== null ? self::tokenKey($token) : null;
        $authenticated = $target !== null;
        $tokenBlocked = $target !== null && self::blocked('token', $target);
        if ($decision['block_only']) {
            if ($tokenBlocked || self::blocked('ip', $ip)) {
                return 404;
            }
            return $mode === 'observe' ? null : 403;
        }
        $class = $decision['class'];

        if ($mode === 'observe') {
            $ipBlocked = self::blocked('ip', $ip);
            $banned = $ipBlocked || $tokenBlocked;
            $predicted = null;
            $delta = 0;
            if (!$decision['trusted']) {
                $state = app(RiskIpScore::class)->find($ip);
                $before = (int)($state->score ?? RiskIpScore::INITIAL);
                $delta = $banned ? $decision['retry_penalty'] : $decision['delta'];
                $delta = RiskIpScore::requestDelta($before, $delta, $authenticated && !$banned);
                $predicted = max(RiskIpScore::MINIMUM, min(RiskIpScore::MAXIMUM, $before + $delta));
            }
            if ($class !== null || ($predicted !== null && $predicted < RiskIpScore::ALLOW) || $decision['observe'] || $delta < 0) {
                Log::info('Subscription risk observation', [
                    'ip' => $ip, 'class' => $class, 'asn' => $decision['asn'], 'score' => $predicted,
                    'ip_blocked' => $ipBlocked, 'token_blocked' => $tokenBlocked,
                ]);
            }
            return $banned ? 404 : null;
        }

        $newTokenBan = false;
        if ($class !== null && $target !== null && !$tokenBlocked) {
            try {
                $newTokenBan = $this->trackToken($target, $userId, $ip, $class);
            } catch (\Exception $e) {
                Log::warning('Subscription risk token counters unavailable', ['exception' => get_class($e)]);
            }
            $tokenBlocked = !$newTokenBan && self::blocked('token', $target);
        }

        if ($decision['trusted']) {
            if ($tokenBlocked || $newTokenBan || self::blocked('ip', $ip)) {
                return 404;
            }
            return $class !== null ? 403 : null;
        }

        $reason = $class ?? ($decision['idc'] && !$decision['idc_exempt'] ? 'datacenter' : 'normal-access');
        $delta = $tokenBlocked ? $decision['retry_penalty'] : $decision['delta'];
        $retryPenalty = $decision['retry_penalty'];
        if ($newTokenBan) {
            $delta -= 40;
            $retryPenalty -= 40;
            $reason .= ':token-ban';
        } elseif ($tokenBlocked) {
            $reason .= ':banned-token';
        }
        $state = app(RiskIpScore::class)->record(
            $ip, $delta, $class !== null || $tokenBlocked, $reason, $retryPenalty, $authenticated
        );
        $banned = $state['ip_banned'] || $tokenBlocked || $newTokenBan;
        $blocked = $banned || $class !== null || $state['score'] < RiskIpScore::ALLOW;

        if ($state['before'] > RiskIpScore::MINIMUM && ($class !== null || $delta < 0 || $blocked || $decision['observe'])) {
            Log::info('Subscription risk decision', [
                'ip' => $ip, 'reason' => $state['reason'], 'class' => $class, 'asn' => $decision['asn'],
                'score_before' => $state['before'], 'score' => $state['score'], 'blocked' => $blocked,
            ]);
        }
        return $banned ? 404 : ($blocked ? 403 : null);
    }

    public static function tokenBanSeconds(int $uniqueIps, int $sameIpHits): int
    {
        $uniqueDays = 180 * ($uniqueIps / 50) ** 2;
        $sameIpDays = ($sameIpHits / 10) ** 3;
        return max(90, min(180, (int)ceil(max($uniqueDays, $sameIpDays)))) * 86400;
    }

    private function trackToken(string $target, int $userId, string $ip, string $class): bool
    {
        $limits = ['scan' => [1, 2, 1800], 'browser' => [10, 15, 300], 'normal' => [5, 10, 300]];
        [$uniqueLimit, $sameLimit, $sameWindow] = $limits[$class];
        $cache = Cache::store('redis');
        $prefix = "v2_risk:vc:{$target}";
        return $cache->lock($prefix . ':lock', 15)->block(2, function () use (
            $cache, $prefix, $target, $userId, $ip, $class, $uniqueLimit, $sameLimit, $sameWindow
        ) {
            if (self::blocked('token', $target)) {
                return false;
            }
            // Counters from before a manual release expire under their old keys.
            $releasedBanId = DB::table('v2_risk_ban')->where(['type' => 'token', 'target' => $target])
                ->whereNotNull('released_at')->max('id');
            $classKey = $releasedBanId ? "{$prefix}:released:{$releasedBanId}:{$class}" : "{$prefix}:{$class}";
            $now = time();
            $ips = $cache->get($classKey . ':ips', []);
            $ips[$ip] = true;
            $cache->put($classKey . ':ips', $ips, 60);
            $ipKey = "{$classKey}:ip:{$ip}";
            $state = $cache->get($ipKey, ['hits' => 0, 'expires' => $now + $sameWindow]);
            if ($state['expires'] <= $now) {
                $state = ['hits' => 0, 'expires' => $now + $sameWindow];
            }
            $hits = ++$state['hits'];
            $cache->put($ipKey, $state, $state['expires'] - $now);
            $unique = count($ips);
            if ($unique < $uniqueLimit && $hits < $sameLimit) {
                return false;
            }

            DB::table('v2_risk_ban')->insert([
                'type' => 'token', 'target' => $target, 'user_id' => $userId, 'source' => 'auto',
                'reason' => $unique >= $uniqueLimit ? 'multi_ip' : 'same_ip_frequency',
                'created_at' => $now, 'expires_at' => $now + self::tokenBanSeconds($unique, $hits),
                'metadata' => json_encode(['risk_class' => $class, 'unique_ips' => $unique, 'same_ip_hits' => $hits]),
            ]);
            return true;
        });
    }

    private static function matches(string $ua, string $rules): bool
    {
        if (strlen($ua) > 2048) {
            return false;
        }
        foreach (SubscribeAccessService::userAgentExpressions($rules) as $expression) {
            $pattern = SubscribeAccessService::userAgentPattern($expression);
            if ($pattern && @preg_match($pattern, $ua) === 1) {
                return true;
            }
        }
        return false;
    }

    private function asnName(string $ip): ?string
    {
        if (self::mmdbStatus() !== 'readable') {
            return null;
        }
        $path = config('risk.mmdb');
        $key = 'v2_risk:asn:' . hash('sha256', $path . ':' . @filemtime($path) . ':' . $ip);
        try {
            return Cache::store('redis')->remember($key, 86400, function () use ($path, $ip) {
                return $this->readAsn($path, $ip) ?? '';
            }) ?: null;
        } catch (\Exception $e) {
            return $this->readAsn($path, $ip);
        }
    }

    private function readAsn(string $path, string $ip): ?string
    {
        try {
            $reader = new \MaxMind\Db\Reader($path);
            try {
                $data = $reader->get($ip);
                return $data['as_name'] ?? null;
            } finally {
                $reader->close();
            }
        } catch (\Exception $e) {
            return null;
        }
    }
}
