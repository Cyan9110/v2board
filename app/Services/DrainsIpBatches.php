<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;
use RuntimeException;

trait DrainsIpBatches
{
    // The caller holds the flush lock. Only acknowledge after all yielded pages were persisted.
    private function pendingPages(): \Generator
    {
        // Resume an interrupted batch before claiming new data. The batch ID survives retries.
        $claim = <<<'LUA'
if redis.call('EXISTS', KEYS[2]) == 1 then
    return redis.call('HGET', KEYS[2], '_batch')
end
if redis.call('EXISTS', KEYS[1]) == 0 then return '' end
redis.call('HSET', KEYS[1], '_batch', ARGV[1])
redis.call('RENAME', KEYS[1], KEYS[2])
redis.call('EXPIRE', KEYS[2], 172800)
return ARGV[1]
LUA;

        $read = <<<'LUA'
if redis.call('HGET', KEYS[1], '_batch') ~= ARGV[1] then return {} end
return redis.call('HSCAN', KEYS[1], ARGV[2], 'COUNT', ARGV[3])
LUA;

        $ack = <<<'LUA'
if redis.call('HGET', KEYS[1], '_batch') ~= ARGV[1] then return 0 end
return redis.call('DEL', KEYS[1])
LUA;

        // At most one retry and one freshly rotated batch per run.
        for ($round = 0; $round < 2; $round++) {
            $id = bin2hex(random_bytes(16));
            $batch = Redis::eval($claim, 2, self::ACTIVE, self::PENDING, $id);
            if ($batch === '') break;
            if (!$batch) throw new RuntimeException('IP buffer claim failed');
            $cursor = '0';
            do {
                $page = Redis::eval($read, 1, self::PENDING, $batch, $cursor, self::BATCH_SIZE);
                if (!$page) throw new RuntimeException('IP buffer batch expired or changed');
                [$cursor, $items] = $page;
                yield [$batch, $items];
            } while ((string)$cursor !== '0');
            if (!Redis::eval($ack, 1, self::PENDING, $batch)) {
                throw new RuntimeException('IP buffer acknowledgement failed');
            }
            if ($batch === $id) break;
        }
    }
}
