<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SubscribeIpScore
{
    public const DEFAULTS = [
        'sub_enabled' => 1,
        'sub_ips1' => 5, 'sub_ips2' => 10, 'sub_ips_points1' => 10, 'sub_ips_points2' => 20,
        'sub_pulls1' => 100, 'sub_pulls2' => 300, 'sub_pulls_points1' => 10, 'sub_pulls_points2' => 20,
        'sub_agents1' => 5, 'sub_agents_points1' => 10,
        'sub_city' => 10, 'sub_province' => 20, 'sub_country' => 30,
    ];

    private const TABLE = 'v2_user_subscribe_ip_log';

    public static function available(array $rules): bool
    {
        return $rules['enabled'] && $rules['sub_enabled'] && Schema::hasTable(self::TABLE);
    }

    private static function daily(string $date)
    {
        return DB::table(self::TABLE)->where('record_date', $date)->where('ip', 'not like', '%:%');
    }

    public static function candidates(string $date, array $rules)
    {
        // A region change requires two addresses. A single address can still trigger frequency or UA rules.
        return self::daily($date)->groupBy('user_id')->havingRaw(
            '(COUNT(DISTINCT ip) >= ? OR SUM(request_count) >= ? OR COUNT(DISTINCT ua_hash) >= ?)',
            [min(2, $rules['sub_ips1']), $rules['sub_pulls1'], $rules['sub_agents1']]
        );
    }

    public static function batch(array $ids, string $date, array $rules): array
    {
        if (!$ids) return [];
        $query = self::daily($date)->whereIn('user_id', $ids);
        $totals = (clone $query)->groupBy('user_id')->selectRaw(
            'user_id, SUM(request_count) AS pulls,
             COUNT(DISTINCT CASE WHEN LENGTH(user_agent) > 0 AND user_agent <> ? THEN ua_hash END) AS agents',
            [SubscribeIpBuffer::OVERFLOW_UA]
        )->get();
        $addresses = $all = $info = $result = [];
        foreach ($query->distinct()->get(['user_id', 'ip']) as $row) {
            $addresses[$row->user_id][$row->ip] = true;
        }
        foreach ($addresses as $ips) {
            if (count($ips) > 1) $all += $ips;
        }
        foreach (array_chunk(array_keys($all), 500) as $chunk) {
            $info += app(ConnectionIpInfo::class)->lookup($chunk);
        }
        foreach ($totals as $row) {
            $ips = $addresses[$row->user_id] ?? [];
            $result[$row->user_id] = self::evaluate(count($ips), (int)$row->pulls, (int)$row->agents,
                LiveConnectionIps::flags($ips, $info), $rules);
        }
        return $result;
    }

    public static function evaluate(int $ips, int $pulls, int $agents, array $flags, array $rules): array
    {
        $reasons = [];
        foreach ([['sub_ips', $ips, '个独立 IPv4', 2], ['sub_pulls', $pulls, '次成功拉取', 2],
            ['sub_agents', $agents, '种 UA', 1]] as [$key, $count, $unit, $tiers]) {
            for ($i = $tiers; $i >= 1; $i--) {
                if ($count < $rules[$key . $i]) continue;
                $points = $rules[$key . '_points' . $i];
                if ($points) $reasons[] = ['label' => "今日订阅 {$count} {$unit}", 'points' => $points];
                break;
            }
        }
        $points = 0;
        foreach (['country' => '跨国家 / 地区', 'province' => '跨省', 'city' => '跨城市'] as $flag => $name) {
            if (in_array($flag, $flags, true) && $rules['sub_' . $flag] > $points) {
                $points = $rules['sub_' . $flag];
                $label = '今日订阅' . $name;
            }
        }
        if ($points) $reasons[] = compact('label', 'points');
        $score = min(100, array_sum(array_column($reasons, 'points')));
        return compact('ips', 'pulls', 'agents', 'score', 'reasons');
    }
}
