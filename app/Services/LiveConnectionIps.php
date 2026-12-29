<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

class LiveConnectionIps
{
    private const KEY = 'v2board:{user-ip}:online';
    public const WINDOW = 100;

    // Index only user IDs. The per-node snapshots remain authoritative for disconnects.
    public static function index(array $ids, int $time): void
    {
        $script = <<<'LUA'
local t = tonumber(ARGV[1])
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', '(' .. (t - tonumber(ARGV[2])))
for i = 3, #ARGV do
    local old = redis.call('ZSCORE', KEYS[1], ARGV[i])
    if not old or tonumber(old) < t then redis.call('ZADD', KEYS[1], t, ARGV[i]) end
end
redis.call('EXPIRE', KEYS[1], 120)
return 1
LUA;
        foreach (array_chunk($ids, 500) as $chunk) {
            Redis::eval($script, 1, self::KEY, $time, self::WINDOW, ...$chunk);
        }
    }

    public static function candidates(int $now, int $after): array
    {
        $ids = Redis::zrangebyscore(self::KEY, $now - self::WINDOW, $now);
        $ids = array_filter(array_map('intval', $ids), static function ($id) use ($after) {
            return $id > $after;
        });
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    public static function recent(array $snapshot, int $now): array
    {
        $connections = [];
        foreach ($snapshot as $node => $report) {
            if (!is_array($report) || !is_array($report['aliveips'] ?? null)) continue;
            $timestamp = (int)($report['lastupdateAt'] ?? 0);
            if ($timestamp < $now - self::WINDOW || $timestamp > $now) continue;
            foreach ($report['aliveips'] as $entry) {
                if (!is_string($entry)) continue;
                $ip = explode('_', $entry, 2)[0];
                if (!filter_var($ip, FILTER_VALIDATE_IP)) continue;
                $packed = inet_pton($ip);
                if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                    $packed = substr($packed, 12);
                }
                $connections[inet_ntop($packed)][$node] = $timestamp;
            }
        }
        return $connections;
    }

    public static function flags(array $live, array $info): array
    {
        $countries = $provinces = $cities = [];
        foreach ($live as $ip => $_) {
            $country = $info[$ip]['country'] ?? null;
            $province = $info[$ip]['province'] ?? null;
            if (!$country || in_array($country, ['未知', '保留地址', 'Reserved'], true)) continue;
            $countries[$country] = true;
            $city = trim($info[$ip]['city'] ?? '');
            if ($city && !in_array($city, ['未知', '保留地址', 'Reserved', 'Unknown'], true)) {
                $cities[$city] = true;
            }
            if ($province && $province !== '未知') $provinces[$country][$province] = true;
        }
        $flags = [];
        if (count($live) > 1) $flags[] = 'multiple';
        if (count($countries) > 1) $flags[] = 'country';
        foreach ($provinces as $regions) {
            if (count($regions) > 1) {
                $flags[] = 'province';
                break;
            }
        }
        if (count($cities) > 1) $flags[] = 'city';
        return $flags;
    }
}
