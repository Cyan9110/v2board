<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class SubscribeIpBuffer
{
    use DrainsIpBatches;

    private const ACTIVE = 'v2board:{subscribe-ip}:active';
    private const PENDING = 'v2board:{subscribe-ip}:pending';
    private const BATCH_SIZE = 250;
    public const UA_LIMIT = 32;
    public const OVERFLOW_UA = '其他客户端（超出每日上限）';

    public static function retentionDays(): int
    {
        $days = filter_var(config('v2board.subscribe_ip_retention_days', 30), FILTER_VALIDATE_INT);
        return $days >= 1 && $days <= 365 ? $days : 30;
    }

    public static function enabled(): bool
    {
        return (bool)config('v2board.subscribe_ip_enabled', 1);
    }

    public static function autoPrune(): bool
    {
        return (bool)config('v2board.subscribe_ip_auto_prune', 1);
    }

    public static function cutoffDate(): string
    {
        return now()->subDays(self::retentionDays() - 1)->toDateString();
    }

    // Bound UA cardinality per account/day while retaining every successful request.
    private const RECORD = <<<'LUA'
local field = ARGV[2]
if redis.call('SISMEMBER', KEYS[2], ARGV[3]) == 0 then
    if redis.call('SCARD', KEYS[2]) >= tonumber(ARGV[4]) then
        field = ARGV[5]
    else
        redis.call('SADD', KEYS[2], ARGV[3])
        redis.call('EXPIRE', KEYS[2], 172800)
    end
end
local t = tonumber(ARGV[1])
local first, last, count = t, t, 1
local old = redis.call('HGET', KEYS[1], field)
if old then
    local a, b, n = string.match(old, '^(%d+):(%d+):(%d+)$')
    first = math.min(t, tonumber(a))
    last = math.max(t, tonumber(b))
    count = tonumber(n) + 1
end
redis.call('HSET', KEYS[1], field, first .. ':' .. last .. ':' .. count)
redis.call('EXPIRE', KEYS[1], 172800)
return 1
LUA;

    public function record(int $uid, string $ip, string $ua, string $protocol, int $time, ?array $delivery = null): void
    {
        if (!self::enabled() || $uid < 1 || !filter_var($ip, FILTER_VALIDATE_IP)) return;
        if (!config('v2board.subscribe_ip_record_ua', 1)) $ua = '';
        if (!config('v2board.subscribe_ip_record_protocol', 1)) {
            $protocol = '';
            $delivery = null;
        }
        $date = date('Y-m-d', $time);
        $ua = mb_strcut(mb_scrub($ua, 'UTF-8'), 0, 255, 'UTF-8');
        $ua = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', $ua));
        $parts = [$date, $uid, $ip, $protocol, $ua];
        if ($delivery !== null) $parts[] = $delivery;
        $field = json_encode($parts, JSON_THROW_ON_ERROR);
        $parts[4] = self::OVERFLOW_UA;
        $overflow = $ua === '' ? $field : json_encode($parts, JSON_THROW_ON_ERROR);
        $uaKey = "v2board:{subscribe-ip}:ua:{$date}:{$uid}";
        if (!Redis::eval(self::RECORD, 2, self::ACTIVE, $uaKey, $time, $field, hash('sha256', $ua), self::UA_LIMIT, $overflow)) {
            throw new RuntimeException('Subscription IP buffer write failed');
        }
    }

    public function flush(): int
    {
        $total = 0;
        $cutoff = self::autoPrune() ? self::cutoffDate() : null;
        foreach ($this->pendingPages() as [$batch, $items]) {
            $rows = [];
            for ($i = 0; $i < count($items); $i += 2) {
                if ($items[$i] === '_batch') continue;
                $parts = json_decode($items[$i], true, 8, JSON_THROW_ON_ERROR);
                [$date, $uid, $ip, $protocol, $ua] = $parts;
                // Pre-migration Redis fields contain five values and no snapshot.
                $delivery = isset($parts[5]) ? json_encode($parts[5], JSON_THROW_ON_ERROR) : null;
                if ($cutoff !== null && $date < $cutoff) continue;
                [$first, $last, $count] = explode(':', $items[$i + 1]);
                $rows[] = [$date, $uid, $ip, $protocol, $ua, hash('sha256', $ua), $first, $last, $count, $batch,
                    $delivery, $delivery === null ? '' : hash('sha256', $delivery)];
            }
            foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
                $this->persist($chunk);
                $total += count($chunk);
                try {
                    app(ConnectionIpInfo::class)->enqueue(array_column($chunk, 2));
                } catch (\Throwable $error) {
                    logger()->warning('订阅 IP 归属地预热失败', ['error' => get_class($error)]);
                }
            }
        }
        return $total;
    }

    protected function persist(array $rows): void
    {
        $values = implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?,?,?,?,?,?)'));
        // MySQL evaluates assignments left to right. Update the retry marker last.
        $sql = 'INSERT INTO v2_user_subscribe_ip_log
            (record_date,user_id,ip,protocol,user_agent,ua_hash,first_seen_at,last_seen_at,request_count,last_batch,delivery,delivery_hash)
            VALUES ' . $values . ' ON DUPLICATE KEY UPDATE
            first_seen_at = LEAST(first_seen_at, VALUES(first_seen_at)),
            last_seen_at = GREATEST(last_seen_at, VALUES(last_seen_at)),
            request_count = IF(last_batch = VALUES(last_batch), request_count, request_count + VALUES(request_count)),
            last_batch = VALUES(last_batch)';
        if (!DB::statement($sql, array_merge(...$rows))) throw new RuntimeException('Subscription IP write failed');
    }
}
