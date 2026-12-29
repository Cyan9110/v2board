<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class UserIpBuffer
{
    // Both keys use the same Redis Cluster slot. Only the active hash accepts writes.
    private const ACTIVE = 'v2board:{user-ip}:active';
    private const PENDING = 'v2board:{user-ip}:pending';
    private const BATCH_SIZE = 250;

    public static function retentionDays(): int
    {
        $days = filter_var(config('v2board.user_ip_retention_days', 30), FILTER_VALIDATE_INT);
        return $days >= 1 && $days <= 365 ? $days : 30;
    }

    public static function cutoffDate(): string
    {
        return now()->subDays(self::retentionDays() - 1)->toDateString();
    }

    private const RECORD = <<<'LUA'
local now = tonumber(ARGV[1])
for i = 2, #ARGV do
    local first, last, count = now, now, 1
    local old = redis.call('HGET', KEYS[1], ARGV[i])
    if old then
        local a, b, n = string.match(old, '^(%d+):(%d+):(%d+)$')
        first = math.min(now, tonumber(a))
        last = math.max(now, tonumber(b))
        count = tonumber(n) + 1
    end
    redis.call('HSET', KEYS[1], ARGV[i], first .. ':' .. last .. ':' .. count)
end
redis.call('EXPIRE', KEYS[1], 172800)
return 1
LUA;

    public function record(string $type, int $nodeId, array $reports, int $time): void
    {
        if ($nodeId < 1 || !preg_match('/^[a-z0-9]{1,24}$/D', $type)) return;
        $date = date('Y-m-d', $time);
        $keys = [];
        foreach ($reports as $uid => $ips) {
            if (!is_int($uid) || $uid < 1 || !is_array($ips)) continue;
            foreach ($ips as $entry) {
                if (!is_string($entry)) continue;
                $ip = explode('_', $entry, 2)[0];
                if (!filter_var($ip, FILTER_VALIDATE_IP)) continue;
                $ip = inet_ntop(inet_pton($ip));
                $keys["$date|$uid|$type|$nodeId|$ip"] = true;
            }
        }
        foreach (array_chunk(array_keys($keys), self::BATCH_SIZE) as $chunk) {
            if (!Redis::eval(self::RECORD, 1, self::ACTIVE, $time, ...$chunk)) {
                throw new RuntimeException('IP buffer write failed');
            }
        }
    }

    // Resume an interrupted batch before claiming new data. The batch ID survives retries.
    private const CLAIM = <<<'LUA'
if redis.call('EXISTS', KEYS[2]) == 1 then
    return redis.call('HGET', KEYS[2], '_batch')
end
if redis.call('EXISTS', KEYS[1]) == 0 then return '' end
redis.call('HSET', KEYS[1], '_batch', ARGV[1])
redis.call('RENAME', KEYS[1], KEYS[2])
redis.call('EXPIRE', KEYS[2], 172800)
return ARGV[1]
LUA;

    private const READ = <<<'LUA'
if redis.call('HGET', KEYS[1], '_batch') ~= ARGV[1] then return {} end
return redis.call('HSCAN', KEYS[1], ARGV[2], 'COUNT', ARGV[3])
LUA;

    private const ACK = <<<'LUA'
if redis.call('HGET', KEYS[1], '_batch') ~= ARGV[1] then return 0 end
return redis.call('DEL', KEYS[1])
LUA;

    public function flush(): int
    {
        $total = 0;
        $cutoff = self::cutoffDate();
        // At most one retry and one freshly rotated batch per run.
        for ($round = 0; $round < 2; $round++) {
            $id = bin2hex(random_bytes(16));
            $batch = Redis::eval(self::CLAIM, 2, self::ACTIVE, self::PENDING, $id);
            if ($batch === '') break;
            if (!$batch) throw new RuntimeException('IP buffer claim failed');
            $cursor = '0';
            do {
                $page = Redis::eval(self::READ, 1, self::PENDING, $batch, $cursor, self::BATCH_SIZE);
                if (!$page) throw new RuntimeException('IP buffer batch expired or changed');
                [$cursor, $items] = $page;
                $rows = [];
                for ($i = 0; $i < count($items); $i += 2) {
                    if ($items[$i] === '_batch') continue;
                    $key = explode('|', $items[$i]);
                    if ($key[0] < $cutoff) continue;
                    $rows[] = array_merge($key, explode(':', $items[$i + 1]), [$batch]);
                }
                foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
                    $this->persist($chunk);
                    $total += count($chunk);
                    // Cache failures must never delay acknowledgement of persisted history.
                    try {
                        app(ConnectionIpInfo::class)->enqueue(array_column($chunk, 4));
                    } catch (\Throwable $error) {
                        report($error);
                    }
                }
            } while ((string)$cursor !== '0');
            if (!Redis::eval(self::ACK, 1, self::PENDING, $batch)) {
                throw new RuntimeException('IP buffer acknowledgement failed');
            }
            if ($batch === $id) break;
        }
        return $total;
    }

    protected function persist(array $rows): void
    {
        $values = implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?,?,?)'));
        // Keep last_batch last: MySQL evaluates assignments left to right.
        $sql = 'INSERT INTO v2_user_ip_log
            (record_date,user_id,node_type,node_id,ip,first_seen_at,last_seen_at,report_count,last_batch)
            VALUES ' . $values . ' ON DUPLICATE KEY UPDATE
            first_seen_at = LEAST(first_seen_at, VALUES(first_seen_at)),
            last_seen_at = GREATEST(last_seen_at, VALUES(last_seen_at)),
            report_count = IF(last_batch = VALUES(last_batch), report_count, report_count + VALUES(report_count)),
            last_batch = VALUES(last_batch)';
        if (!DB::statement($sql, array_merge(...$rows))) throw new RuntimeException('IP history write failed');
    }
}
