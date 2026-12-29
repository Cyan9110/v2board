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
    private const SCAN_SIZE = 1000;

    public function fetch(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate([
            'start' => 'nullable|date_format:Y-m-d',
            'end' => 'nullable|date_format:Y-m-d',
            'days' => 'nullable|integer|in:1,7,30',
            'ip' => 'nullable|string|max:64',
            'family' => 'nullable|in:4,6',
            'account' => 'nullable|string|max:255',
            'node' => 'nullable|string|max:255',
            'region' => 'nullable|string|max:100',
            'operator' => 'nullable|string|max:100',
            'min_accounts' => 'nullable|integer|min:1|max:100000000',
            'sort' => 'nullable|in:' . implode(',', self::SORTS),
            'direction' => 'nullable|in:asc,desc',
            'size' => 'nullable|integer|in:10,20,50,100',
            'offset' => 'nullable|integer|min:0|max:100000000',
        ]);
        ['start' => $start, 'end' => $end, 'today' => $today, 'earliest' => $earliest] = $this->range($input);

        $query = DB::table('v2_user_ip_log')->whereBetween('record_date', [$start, $end]);
        if (!empty($input['ip'])) $this->filterIp($query, trim($input['ip']));
        if (isset($input['family'])) $query->where('ip', $input['family'] == 6 ? 'like' : 'not like', '%:%');
        $account = trim($input['account'] ?? '');
        if ($account !== '') {
            if (ctype_digit($account)) {
                $query->where('user_id', $account);
            } else {
                $query->whereIn('user_id', DB::table('v2_user')->select('id')->where('email', $account));
            }
        }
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
        $size = (int)($input['size'] ?? 20);
        $offset = (int)($input['offset'] ?? 0);
        $region = trim($input['region'] ?? '');
        $operator = trim($input['operator'] ?? '');
        $scan = $region !== '' || $operator !== '';
        $limit = $scan ? self::SCAN_SIZE : $size;
        $rows = $query->orderBy($input['sort'] ?? 'last_seen', $input['direction'] ?? 'desc')
            ->orderBy('ip')->offset($offset)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $info = $lookup->lookup($rows->pluck('ip')->all());
        $records = [];
        $processed = 0;
        foreach ($rows as $row) {
            $detail = $info[$row->ip] ?? [];
            $location = implode(' ', array_filter([$detail['country'] ?? '', $detail['province'] ?? '', $detail['city'] ?? '']));
            $network = trim(($detail['operator'] ?? '') . ' ' . ($detail['asn'] ?? ''));
            if (($region === '' || stripos(str_replace(' ', '', $location), str_replace(' ', '', $region)) !== false)
                && ($operator === '' || stripos($network, $operator) !== false)) {
                if (count($records) === $size) {
                    $more = true;
                    break;
                }
                $row->location = $location;
                $row->operator = $detail['operator'] ?? null;
                $row->asn = $detail['asn'] ?? null;
                $records[] = $row;
            }
            $processed++;
        }
        return response()->json(['data' => [
            'records' => $records, 'next' => $more ? $offset + $processed : null,
            'start' => $start, 'end' => $end, 'earliest' => $earliest, 'today' => $today,
            'timezone' => config('app.timezone'), 'scanned' => $processed,
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function range(array $input): array
    {
        if (!Schema::hasTable('v2_user_ip_log')) {
            abort(422, '请先执行用户连接 IP 历史表迁移。');
        }
        $now = now();
        $today = $now->toDateString();
        $earliest = $now->copy()->subDays(UserIpBuffer::retentionDays() - 1)->toDateString();
        $start = $input['start'] ?? max($earliest, $now->copy()->subDays(($input['days'] ?? 1) - 1)->toDateString());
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
            'start' => 'required_with:end|date_format:Y-m-d',
            'end' => 'required_with:start|date_format:Y-m-d',
            'days' => 'integer|between:1,365',
            'page' => 'integer|min:1|max:1000000',
        ]);
        ['start' => $start, 'end' => $end] = $this->range($input + ['days' => 30]);
        $query = DB::table('v2_user_ip_log')
            ->where('ip', inet_ntop(inet_pton($input['ip'])))
            ->whereBetween('record_date', [$start, $end]);
        $total = (clone $query)->distinct()->count('user_id');
        $pages = max(1, (int)ceil($total / 10));
        $page = min($pages, (int)($input['page'] ?? 1));
        $records = $query->selectRaw('user_id, COUNT(DISTINCT node_type, node_id) AS nodes,
                COUNT(DISTINCT record_date) AS active_days, MIN(first_seen_at) AS first_seen,
                MAX(last_seen_at) AS last_seen, SUM(report_count) AS reports')
            ->groupBy('user_id')->orderByDesc('last_seen')->orderBy('user_id')
            ->forPage($page, 10)->get();

        $accounts = DB::table('v2_user as u')->leftJoin('v2_plan as p', 'p.id', '=', 'u.plan_id')
            ->whereIn('u.id', $records->pluck('user_id'))
            ->get(['u.id', 'u.email', 'u.banned', 'u.created_at', 'u.expired_at',
                'u.transfer_enable', 'u.u', 'u.d', 'p.name as plan_name'])->keyBy('id');
        foreach ($records as $record) {
            $record->account = $accounts->get($record->user_id);
        }
        $timezone = config('app.timezone');
        return response()->json(['data' => compact('records', 'total', 'page', 'pages', 'start', 'end', 'timezone')])
            ->header('Cache-Control', 'private, no-store');
    }

    private function filterIp($query, string $value): void
    {
        $parts = explode('/', $value, 2);
        $address = @inet_pton($parts[0]);
        if ($address === false) abort(422, '请输入有效的 IP 地址或 CIDR 网段');
        if (!isset($parts[1])) {
            $query->where('ip', inet_ntop($address));
            return;
        }
        $bytes = strlen($address);
        if (!ctype_digit($parts[1]) || (int)$parts[1] > $bytes * 8) abort(422, '网段前缀长度无效');
        $low = $high = '';
        for ($i = 0; $i < $bytes; $i++) {
            $bits = max(0, min(8, (int)$parts[1] - $i * 8));
            $mask = (255 << (8 - $bits)) & 255;
            $low .= chr(ord($address[$i]) & $mask);
            $high .= chr(ord($address[$i]) | (255 ^ $mask));
        }
        $query->whereRaw('LENGTH(INET6_ATON(ip)) = ? AND INET6_ATON(ip) BETWEEN UNHEX(?) AND UNHEX(?)',
            [$bytes, bin2hex($low), bin2hex($high)]);
    }
}
