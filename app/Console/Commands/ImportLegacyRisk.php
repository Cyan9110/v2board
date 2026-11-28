<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RiskControlService;
use App\Services\RiskIpScore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ImportLegacyRisk extends Command
{
    protected $signature = 'risk:import-legacy
        {--whitelist= : Path to ip-service/whitelist.txt}
        {--redis : Also import scores and Token bans from the legacy Redis database}
        {--host=127.0.0.1 : Legacy Redis host or Unix socket path}
        {--port=6379 : Legacy Redis port}
        {--db=0 : Legacy Redis database index}
        {--dry-run : Count valid candidates without writing}';

    protected $description = 'Import the legacy IP whitelist, scores and Token bans';

    public function handle(RiskIpScore $scores)
    {
        $file = $this->option('whitelist') ?: base_path('ip-service/whitelist.txt');
        $contents = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        if ($contents === false) {
            $this->error('Cannot read the legacy whitelist file.');
            return 1;
        }

        $ips = RiskControlService::ipList($contents);
        $dryRun = (bool)$this->option('dry-run');
        $redis = null;
        $ipCount = $tokenCount = 0;
        try {
            if ($this->option('redis')) {
                if (!class_exists(\Redis::class)) {
                    $this->error('The PHP Redis extension is required for --redis.');
                    return 1;
                }
                $redis = $this->connectLegacyRedis();
                foreach ($this->keys($redis, 'score:*') as $key) {
                    $legacyIp = substr($key, strlen('score:'));
                    $ip = RiskControlService::normalizeIp($legacyIp);
                    $score = $redis->get($key);
                    $ttl = (int)$redis->ttl($key);
                    if (!$ip || $score === false || !preg_match('/\A-?\d+\z/', $score) || $ttl === -2) {
                        continue;
                    }
                    $lastSeen = (int)$redis->get('lastseen:' . $legacyIp);
                    $ipCount += (int)($dryRun || $scores->import(
                        $ip, (int)$score, $lastSeen > 0 ? intdiv($lastSeen, 1000) : null, $ttl < 0 ? null : max(1, $ttl)
                    ));
                }
                foreach ($this->keys($redis, 'blocked_vc:*') as $key) {
                    $token = substr($key, strlen('blocked_vc:'));
                    $payload = json_decode($redis->get($key) ?: '{}', true);
                    $ttl = (int)$redis->ttl($key);
                    $tokenCount += (int)$this->importToken($token, is_array($payload) ? $payload : [], $ttl, $dryRun);
                }
            }

            if (!$dryRun) {
                DB::transaction(function () use ($ips) {
                    DB::table('v2_risk_settings')->insertOrIgnore(['key' => 'rules', 'value' => '{}']);
                    $query = DB::table('v2_risk_settings')->where('key', 'rules');
                    $query->lockForUpdate()->first();
                    $rules = RiskControlService::settings();
                    $rules['ip_allow'] = implode("\n", array_unique(array_merge(
                        RiskControlService::ipList($rules['ip_allow']), $ips
                    )));
                    $query->update(['value' => json_encode($rules, JSON_THROW_ON_ERROR)]);
                }, 3);
            }
        } catch (\Exception $e) {
            $this->error('Legacy import failed (' . get_class($e) . '). Check the connection and retry.');
            return 1;
        } finally {
            if ($redis) {
                $redis->close();
            }
        }

        $this->info(($dryRun ? 'Candidates' : 'Processed') . ': ' . count($ips)
            . " whitelist IPs, {$ipCount} IP scores, {$tokenCount} Token bans.");
        return 0;
    }

    private function connectLegacyRedis(): \Redis
    {
        $redis = new \Redis();
        if (!$redis->connect($this->option('host'), (int)$this->option('port'), 3, null, 0, 5)) {
            throw new \RuntimeException('Cannot connect to legacy Redis.');
        }
        $username = config('risk.legacy_redis_username');
        $password = config('risk.legacy_redis_password');
        if ($password !== null && !$redis->auth($username ? [$username, $password] : $password)) {
            throw new \RuntimeException('Cannot authenticate to legacy Redis.');
        }
        if (!$redis->select((int)$this->option('db'))) {
            throw new \RuntimeException('Cannot select the legacy Redis database.');
        }
        return $redis;
    }

    private function keys(\Redis $redis, string $pattern): \Generator
    {
        $cursor = null;
        do {
            $keys = $redis->scan($cursor, $pattern, 500);
            if ($cursor === null) {
                throw new \RuntimeException('Cannot scan legacy Redis.');
            }
            yield from $keys ?: [];
        } while ((string)$cursor !== '0');
    }

    private function importToken(string $token, array $payload, int $ttl, bool $dryRun): bool
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/i', $token) || $ttl <= 0) {
            return false;
        }
        $userId = User::where('token', strtolower($token))->value('id');
        if (!$userId || $dryRun) {
            return (bool)$userId;
        }

        $target = RiskControlService::tokenKey($token);
        return Cache::store('redis')->lock("v2_risk:vc:{$target}:lock", 15)->block(2, function () use (
            $target, $userId, $payload, $ttl
        ) {
            $now = time();
            $createdAt = (int)($payload['blockedAt'] ?? 0) > 0 ? intdiv((int)$payload['blockedAt'], 1000) : $now;
            $metadata = [
                'risk_class' => (string)($payload['riskClass'] ?? ''),
                'unique_ips' => (int)($payload['uniqueIps'] ?? 0),
                'same_ip_hits' => (int)($payload['sameIpHits'] ?? 0),
            ];
            $legacy = DB::table('v2_risk_ban')->where([
                'type' => 'token', 'target' => $target, 'source' => 'legacy',
            ]);
            if ($legacy->where(function ($query) use ($createdAt, $now, $ttl) {
                $query->where('created_at', $createdAt)->orWhereBetween('expires_at', [$now + $ttl - 1, $now + $ttl + 1]);
            })->exists()) {
                return false;
            }
            DB::table('v2_risk_ban')->insert([
                'type' => 'token', 'target' => $target, 'user_id' => $userId, 'source' => 'legacy',
                'reason' => substr((string)($payload['reason'] ?? 'legacy-token-ban'), 0, 255),
                'created_at' => $createdAt, 'expires_at' => $now + $ttl,
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            ]);
            return true;
        });
    }
}
