<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class RiskIpScore
{
    public const INITIAL = 70;
    public const MINIMUM = -100;
    public const MAXIMUM = 200;
    public const ALLOW = 40;
    private const HOUR = 3600;
    private const COOLDOWN = 7200;

    public function record(string $ip, int $delta, bool $violation, string $reason, int $retryPenalty, bool $authenticated): array
    {
        return DB::transaction(function () use ($ip, $delta, $violation, $reason, $retryPenalty, $authenticated) {
            $state = $this->lock($ip);
            $now = time();
            $ipBanned = RiskControlService::blocked('ip', $ip);
            if ($ipBanned) {
                $delta = $retryPenalty;
                $violation = true;
                $reason = 'banned-ip:' . $reason;
            }
            $before = (int)$state->score;
            $delta = self::requestDelta($before, $delta, $authenticated && !$violation);

            $score = self::clamp($before + $delta);
            if ($score <= 0) {
                $this->ensureBan($ip, $reason, $now);
            }
            $dynamic = $this->activeDynamic($ip)->exists();
            $lastViolation = $violation ? $now : $state->last_violation_at;
            $nextRecovery = null;
            if ($score < self::INITIAL) {
                $nextRecovery = $violation || !$state->next_recovery_at
                    ? self::firstRecovery($now, $lastViolation)
                    : $state->next_recovery_at;
            }
            if ($delta !== 0 || $violation) {
                $this->rows()->where('ip', $ip)->update([
                    'score' => $score,
                    'last_reason' => $delta < 0 ? $reason : $state->last_reason,
                    'last_violation_at' => $lastViolation,
                    'next_recovery_at' => $nextRecovery,
                    'expires_at' => $dynamic ? null : $now + self::ttl($score),
                ]);
            }
            return ['before' => $before, 'score' => $score, 'ip_banned' => $ipBanned || $dynamic, 'reason' => $reason];
        }, 3);
    }

    public static function requestDelta(int $before, int $delta, bool $allowGain): int
    {
        if (!$allowGain) {
            return min(0, $delta);
        }
        return $delta === 0 && $before < self::INITIAL ? 1 : $delta;
    }

    public function find(string $ip): ?object
    {
        return $this->notExpired($this->rows()->where('ip', $ip), time())->first();
    }

    public function recoverDue(int $now): int
    {
        $count = 0;
        $this->notExpired($this->rows()->where('next_recovery_at', '<=', $now), $now)
            ->chunkById(500, function ($rows) use ($now, &$count) {
                foreach ($rows as $row) {
                    $count += (int)$this->recover($row->ip, $now);
                }
            }, 'ip');

        $this->rows()->where('expires_at', '<=', $now)->chunkById(500, function ($rows) use ($now) {
            $this->rows()->whereIn('ip', $rows->pluck('ip')->all())->where('expires_at', '<=', $now)->delete();
        }, 'ip');
        return $count;
    }

    public function resetAndRelease(string $ip, int $banId, int $adminId): bool
    {
        return DB::transaction(function () use ($ip, $banId, $adminId) {
            $this->lock($ip);
            $now = time();
            if (!$this->activeDynamic($ip)->where('id', $banId)->update([
                'released_at' => $now, 'released_by' => $adminId,
            ])) {
                return false;
            }
            $this->rows()->where('ip', $ip)->update($this->initialState($now));
            return true;
        }, 3);
    }

    public function import(string $ip, int $score, ?int $lastViolation, ?int $remaining): bool
    {
        return DB::transaction(function () use ($ip, $score, $lastViolation, $remaining) {
            $now = time();
            $score = self::clamp($score);
            $inserted = $this->rows()->insertOrIgnore([
                'ip' => $ip, 'score' => $score, 'last_reason' => 'legacy-score',
                'last_violation_at' => $lastViolation,
                'next_recovery_at' => $score < self::INITIAL ? self::firstRecovery($now, $lastViolation) : null,
                'expires_at' => $score <= 0 ? null : $now + ($remaining ?? self::ttl($score)),
            ]);
            if ($inserted && $score <= 0) {
                $this->ensureBan($ip, 'legacy-score', $now);
            }
            return (bool)$inserted;
        }, 3);
    }

    public static function recoveryStep(int $score): int
    {
        if ($score >= self::INITIAL) {
            return 0;
        }
        if ($score < 0) {
            $rate = $score <= -80 ? 1 : ($score <= -40 ? 2 : 5);
            $step = intdiv(abs($score) * $rate + 99, 100);
        } else {
            $step = min(2, intdiv((self::INITIAL - $score) * 3 + 99, 100));
        }
        return max(1, min(3, $step));
    }

    private function recover(string $ip, int $now): bool
    {
        return DB::transaction(function () use ($ip, $now) {
            $state = $this->notExpired($this->rows()->where('ip', $ip), $now)->lockForUpdate()->first();
            if (!$state || !$state->next_recovery_at || $state->next_recovery_at > $now) {
                return false;
            }
            $old = (int)$state->score;
            $score = min(self::INITIAL, $old + self::recoveryStep($old));
            if ($score >= self::ALLOW) {
                $this->activeDynamic($ip)->update(['released_at' => $now]);
            }
            $this->rows()->where('ip', $ip)->update([
                'score' => $score,
                'next_recovery_at' => $score < self::INITIAL ? (intdiv($now, self::HOUR) + 1) * self::HOUR : null,
                'expires_at' => $this->activeDynamic($ip)->exists() ? null
                    : max((int)$state->expires_at, $now + self::ttl($score)),
            ]);
            return $old !== $score;
        }, 3);
    }

    private function lock(string $ip): object
    {
        $query = $this->rows()->where('ip', $ip);
        $state = $query->lockForUpdate()->first();
        $now = time();
        $initial = $this->initialState($now);
        if (!$state) {
            if ($this->rows()->insertOrIgnore(['ip' => $ip] + $initial)) {
                return (object)$initial;
            }
            $state = $query->first();
        }
        if ($state->expires_at !== null && $state->expires_at <= $now) {
            $this->rows()->where('ip', $ip)->update($initial);
            return (object)$initial;
        }
        return $state;
    }

    private function initialState(int $now): array
    {
        return [
            'score' => self::INITIAL, 'last_reason' => null, 'last_violation_at' => null,
            'next_recovery_at' => null, 'expires_at' => $now + self::ttl(self::INITIAL),
        ];
    }

    private function ensureBan(string $ip, string $reason, int $now): void
    {
        if (!$this->activeDynamic($ip)->exists()) {
            DB::table('v2_risk_ban')->insert([
                'type' => 'ip', 'target' => $ip, 'source' => 'auto', 'reason' => $reason,
                'dynamic' => true, 'created_at' => $now, 'expires_at' => 0,
            ]);
        }
    }

    private function activeDynamic(string $ip)
    {
        return RiskControlService::active()->where(['type' => 'ip', 'target' => $ip, 'dynamic' => true]);
    }

    private function rows()
    {
        return DB::table('v2_risk_ip_score');
    }

    private function notExpired($query, int $now)
    {
        return $query->where(function ($query) use ($now) {
            $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
        });
    }

    private static function clamp(int $score): int
    {
        return max(self::MINIMUM, min(self::MAXIMUM, $score));
    }

    private static function firstRecovery(int $now, ?int $lastViolation): int
    {
        $nextHour = (intdiv($now, self::HOUR) + 1) * self::HOUR;
        $eligible = $lastViolation === null ? 0 : $lastViolation + self::COOLDOWN;
        return max($nextHour, intdiv($eligible + self::HOUR - 1, self::HOUR) * self::HOUR);
    }

    private static function ttl(int $score): int
    {
        return ($score < 0 ? 7 : ($score > 150 ? 30 : 1)) * 86400;
    }
}
