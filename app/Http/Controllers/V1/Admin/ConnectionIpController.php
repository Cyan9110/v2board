<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\ConnectionIpInfo;
use App\Services\UserIpBuffer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ConnectionIpController extends Controller
{
    private const SORTS = ['last_seen', 'first_seen', 'accounts', 'nodes', 'reports'];
    use IpManagementQueries;

    private const SCAN_SIZE = 1000;

    public function fetch(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate($this->ipRules() + [
            'node' => 'nullable|string|max:255',
        ]);
        ['start' => $start, 'end' => $end, 'today' => $today, 'earliest' => $earliest] = $this->range($input);

        $query = DB::table('v2_user_ip_log')->whereBetween('record_date', [$start, $end]);
        $this->filterAddresses($query, $input);
        $node = trim($input['node'] ?? '');
        if ($node !== '') {
            if (ctype_digit($node)) {
                $query->where('node_id', $node);
            } else {
                $query->where(function ($nodes) use ($node) {
                    foreach (['v2node', 'vmess', 'vless', 'trojan', 'shadowsocks', 'tuic', 'anytls', 'hysteria'] as $type) {
                        $nodes->orWhere(function ($part) use ($type, $node) {
                            $part->where('node_type', $type)->whereIn('node_id',
                                DB::table('v2_server_' . $type)->select('id')->whereRaw('LOCATE(?, name) > 0', [$node]));
                        });
                    }
                });
            }
        }
        $query->selectRaw('ip, COUNT(DISTINCT user_id) AS accounts, COUNT(DISTINCT node_type, node_id) AS nodes,
            MIN(first_seen_at) AS first_seen, MAX(last_seen_at) AS last_seen, SUM(report_count) AS reports')
            ->groupBy('ip');
        if (($input['min_accounts'] ?? 1) > 1) {
            $query->havingRaw('COUNT(DISTINCT user_id) >= ?', [(int)$input['min_accounts']]);
        }
        return $this->ipPage($query, $input, $lookup, compact('start', 'end', 'earliest', 'today'));
    }

    private function range(array $input): array
    {
        if (!Schema::hasTable('v2_user_ip_log')) {
            abort(422, '请先执行用户连接 IP 历史表迁移。');
        }
        $now = now();
        $today = $now->toDateString();
        $earliest = $now->copy()->subDays(UserIpBuffer::retentionDays() - 1)->toDateString();
        $start = $input['start'] ?? max($earliest, $now->copy()->subDays(($input['days'] ?? 30) - 1)->toDateString());
        $end = $input['end'] ?? $today;
        if ($start < $earliest || $end > $today || $start > $end) {
            abort(422, "请选择 {$earliest} 至 {$today} 内的有效日期范围");
        }

        return compact('start', 'end', 'today', 'earliest');
    }

    public function statistics(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate([
            'start' => 'required_with:end|date_format:Y-m-d',
            'end' => 'required_with:start|date_format:Y-m-d',
            'days' => 'integer|in:1,7,30',
        ]);
        $range = $this->range($input);
        $key = 'connection_ip:stats:v1:' . $range['start'] . ':' . $range['end'];
        $stats = cache()->remember($key, 300, function () use ($range, $lookup) {
            $query = DB::table('v2_user_ip_log')->whereBetween('record_date', [$range['start'], $range['end']]);
            $summary = (clone $query)->selectRaw('COUNT(DISTINCT user_id) AS accounts,
                COUNT(DISTINCT node_type, node_id) AS nodes, COALESCE(SUM(report_count), 0) AS reports')->first();
            $daily = (clone $query)->selectRaw('record_date, COUNT(DISTINCT ip) AS ips')
                ->groupBy('record_date')->pluck('ips', 'record_date');
            $trend = [];
            for ($day = new \DateTimeImmutable($range['start']); $day->format('Y-m-d') <= $range['end']; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $trend[] = ['name' => $date, 'count' => (int)($daily[$date] ?? 0)];
            }

            $ipv4 = $ipv6 = $shared = 0;
            $groups = ['country' => [], 'province' => [], 'city' => [], 'operator' => []];
            // Each address contributes once across the entire range, regardless of node or day.
            $query->selectRaw('ip, COUNT(DISTINCT user_id) AS accounts')->groupBy('ip')
                ->chunkById(self::SCAN_SIZE, function ($rows) use ($lookup, &$ipv4, &$ipv6, &$shared, &$groups) {
                    $info = $lookup->lookup($rows->pluck('ip')->all());
                    foreach ($rows as $row) {
                        if (strpos($row->ip, ':') === false) $ipv4++;
                        else $ipv6++;
                        if ($row->accounts > 1) $shared++;
                        $detail = $info[$row->ip] ?? [];
                        $country = $detail['country'] ?? '未知';
                        $province = $detail['province'] ?? '未知';
                        $city = $detail['city'] ?? '未知';
                        $labels = [
                            'country' => $country,
                            'province' => $province === '未知' ? '未知' : "$country · $province",
                            'city' => $city === '未知' ? '未知' : "$country · $province · $city",
                            'operator' => $detail['operator'] ?? '未知',
                        ];
                        foreach ($labels as $type => $label) {
                            $groups[$type][$label] = ($groups[$type][$label] ?? 0) + 1;
                        }
                    }
                }, 'ip');
            $distribution = [];
            foreach ($groups as $type => $counts) {
                arsort($counts, SORT_NUMERIC);
                $distribution[$type] = [];
                foreach ($counts as $name => $count) {
                    $distribution[$type][] = ['name' => (string)$name, 'count' => $count];
                }
            }
            $generated = now()->format('Y-m-d H:i:s');
            return compact('summary', 'ipv4', 'ipv6', 'shared', 'trend', 'distribution', 'generated');
        });
        return response()->json(['data' => $range + $stats + ['timezone' => config('app.timezone')]])
            ->header('Cache-Control', 'private, no-store');
    }

    public function accounts(Request $request)
    {
        $input = $request->validate([
            'ip' => 'required|ip',
            'include_mapped' => 'boolean',
            'start' => 'required_with:end|date_format:Y-m-d',
            'end' => 'required_with:start|date_format:Y-m-d',
            'days' => 'integer|between:1,365',
            'page' => 'integer|min:1|max:1000000',
        ]);
        ['start' => $start, 'end' => $end] = $this->range($input + ['days' => 30]);
        $query = DB::table('v2_user_ip_log')
            ->whereIn('ip', UserIpBuffer::historyAddresses($input['ip'], !empty($input['include_mapped'])))
            ->whereBetween('record_date', [$start, $end]);
        $total = (clone $query)->distinct()->count('user_id');
        $pages = max(1, (int)ceil($total / 10));
        $page = min($pages, (int)($input['page'] ?? 1));
        $records = $query->selectRaw('user_id, COUNT(DISTINCT node_type, node_id) AS nodes,
                COUNT(DISTINCT record_date) AS active_days, MIN(first_seen_at) AS first_seen,
                MAX(last_seen_at) AS last_seen, SUM(report_count) AS reports')
            ->groupBy('user_id')->orderByDesc('last_seen')->orderBy('user_id')
            ->forPage($page, 10)->get();

        return $this->accountPage($records, compact('total', 'page', 'pages', 'start', 'end'));
    }
}
