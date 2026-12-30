<?php

namespace App\Services;

class AccountIpScore
{
    public const DEFAULTS = [
        'enabled' => 1,
        'live1' => 3, 'live2' => 5, 'live3' => 8,
        'live_points1' => 10, 'live_points2' => 25, 'live_points3' => 35,
        'today1' => 8, 'today2' => 15, 'today3' => 30,
        'today_points1' => 5, 'today_points2' => 15, 'today_points3' => 25,
        'city' => 20, 'province' => 20, 'country' => 40, 'medium' => 40, 'high' => 70,
    ] + SubscribeIpScore::DEFAULTS;

    public static function normalize($input): array
    {
        if (!is_array($input) || array_diff_key(self::DEFAULTS, $input) || array_diff_key($input, self::DEFAULTS)) {
            throw new \InvalidArgumentException('评分规则字段不完整或包含未知字段');
        }
        foreach ($input as $key => $value) {
            $count = preg_match('/^(live|today|sub_ips|sub_pulls|sub_agents)[123]$/D', $key);
            $max = $count ? 10000 : (in_array($key, ['enabled', 'sub_enabled'], true) ? 1 : 100);
            if ($key === 'sub_agents1') $max = SubscribeIpBuffer::UA_LIMIT;
            if ($key === 'sub_pulls1' || $key === 'sub_pulls2') $max = 100000000;
            $min = $count || $key === 'medium' ? 1 : 0;
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^[0-9]{1,9}$/D', (string)$value)
                || (int)$value < $min || (int)$value > $max) {
                throw new \InvalidArgumentException("请检查 {$key}，须为 {$min} 至 {$max} 的整数");
            }
            $input[$key] = (int)$value;
        }
        foreach (['live' => 3, 'today' => 3, 'sub_ips' => 2, 'sub_pulls' => 2] as $type => $tiers) {
            for ($i = 1; $i < $tiers; $i++) {
                if ($input[$type . $i] >= $input[$type . ($i + 1)]
                    || $input[$type . '_points' . $i] > $input[$type . '_points' . ($i + 1)]) {
                    throw new \InvalidArgumentException('各档阈值须递增，分值不能逐档降低');
                }
            }
        }
        if ($input['medium'] >= $input['high']) {
            throw new \InvalidArgumentException('高风险起分须大于中风险起分');
        }
        return $input;
    }

    public static function rules(): array
    {
        try {
            $stored = config('v2board.ip_risk_rules', self::DEFAULTS);
            // Existing installations may have custom rules saved before city detection.
            if (is_array($stored)) $stored += ['city' => self::DEFAULTS['city']] + SubscribeIpScore::DEFAULTS;
            return self::normalize($stored);
        } catch (\InvalidArgumentException $error) {
            return self::DEFAULTS;
        }
    }

    public static function level(int $score, array $rules): string
    {
        return $score >= $rules['high'] ? '高' : ($score >= $rules['medium'] ? '中' : ($score > 0 ? '低' : '未触发'));
    }

    public static function evaluate(int $online, array $flags, ?int $today, array $rules, ?array $subscription = null): ?array
    {
        if (!$rules['enabled']) return null;
        $reasons = [];
        foreach ([['live', $online, '同时在线'], ['today', $today, '今日已入库']] as [$type, $count, $label]) {
            if ($count === null) continue;
            for ($i = 3; $i >= 1; $i--) {
                if ($count < $rules[$type . $i]) continue;
                $points = $rules[$type . '_points' . $i];
                if ($points) $reasons[] = ['label' => "{$label} {$count} 个独立 IPv4", 'points' => $points];
                break;
            }
        }
        $points = 0;
        foreach (['country' => '跨国家 / 地区', 'province' => '跨省', 'city' => '跨城市'] as $flag => $name) {
            if (in_array($flag, $flags, true) && $rules[$flag] > $points) {
                $points = $rules[$flag];
                $label = ($today === null ? '当前' : '今日') . $name;
            }
        }
        if ($points) $reasons[] = compact('label', 'points');
        if ($subscription) $reasons = array_merge($reasons, $subscription['reasons']);
        $score = min(100, array_sum(array_column($reasons, 'points')));
        $level = self::level($score, $rules);
        return compact('score', 'level', 'reasons', 'online', 'today', 'subscription');
    }
}
