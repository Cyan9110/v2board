<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\SubscribeIpBuffer;
use App\Services\SubscribeIpScore;
use App\Services\AccountIpScore;
use App\Models\User;
use App\Services\ConnectionIpInfo;
use App\Services\RiskControlService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SubscribeIpController extends Controller
{
    use IpManagementQueries;

    private const SORTS = ['last_seen', 'first_seen', 'accounts', 'agents', 'formats', 'pulls'];
    private const TABLE = 'v2_user_subscribe_ip_log';
    private const PAGE_SIZE = 10;

    private function range(array $input): array
    {
        if (!Schema::hasTable(self::TABLE)) abort(422, '请先执行订阅 IP 数据库迁移');
        $now = now();
        $today = $now->toDateString();
        $retention = SubscribeIpBuffer::retentionDays();
        $earliest = $now->copy()->subDays($retention - 1)->toDateString();
        $start = $input['start'] ?? $now->copy()->subDays(min($retention, $input['days'] ?? 30) - 1)->toDateString();
        $end = $input['end'] ?? $today;
        if ($start < $earliest || $end > $today || $start > $end) {
            abort(422, "请选择 {$earliest} 至 {$today} 内的有效日期范围");
        }
        return compact('start', 'end', 'today', 'earliest', 'retention') + ['enabled' => SubscribeIpBuffer::enabled()];
    }

    public function fetch(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate(['days' => 'nullable|integer|between:1,365'] + $this->ipRules() + [
            'ua' => 'nullable|string|max:255',
            'protocol' => 'nullable|string|max:64',
            'min_pulls' => 'nullable|integer|min:1|max:100000000',
        ]);
        $range = $this->range($input);
        $query = DB::table(self::TABLE)->whereBetween('record_date', [$range['start'], $range['end']]);
        $this->filterAddresses($query, $input);
        $ua = trim($input['ua'] ?? '');
        $protocol = trim($input['protocol'] ?? '');
        if ($ua !== '') $query->whereRaw('LOCATE(LOWER(?), LOWER(user_agent)) > 0', [$ua]);
        if ($protocol !== '') $query->whereRaw('LOWER(protocol) = ?', [strtolower($protocol)]);
        $query->selectRaw('ip, COUNT(DISTINCT user_id) AS accounts, COUNT(DISTINCT CASE WHEN LENGTH(user_agent) > 0 THEN ua_hash END) AS agents,
            COUNT(DISTINCT CASE WHEN LENGTH(protocol) > 0 THEN protocol END) AS formats, SUM(request_count) AS pulls,
            MIN(first_seen_at) AS first_seen, MAX(last_seen_at) AS last_seen')->groupBy('ip');
        if (($input['min_accounts'] ?? 1) > 1) {
            $query->havingRaw('COUNT(DISTINCT user_id) >= ?', [(int)$input['min_accounts']]);
        }
        if (($input['min_pulls'] ?? 1) > 1) {
            $query->havingRaw('SUM(request_count) >= ?', [(int)$input['min_pulls']]);
        }
        return $this->ipPage($query, $input, $lookup, $range);
    }

    public function anomalies(Request $request)
    {
        $input = $request->validate([
            'after' => 'integer|min:0',
            'minimum' => 'integer|between:1,100',
        ]);
        $date = now()->toDateString();
        $rules = AccountIpScore::rules();
        if (!Schema::hasTable(self::TABLE)) abort(422, '请先执行订阅 IP 数据库迁移');
        $enabled = (bool)($rules['enabled'] && $rules['sub_enabled']);
        $records = [];
        $next = null;
        if ($enabled) {
            $ids = SubscribeIpScore::candidates($date, $rules)->where('user_id', '>', $input['after'] ?? 0)
                ->orderBy('user_id')->limit(201)->pluck('user_id')->all();
            $batch = array_slice($ids, 0, 200);
            $scores = SubscribeIpScore::batch($batch, $date, $rules);
            $emails = User::whereIn('id', $batch)->pluck('email', 'id');
            foreach ($batch as $index => $id) {
                $next = isset($ids[$index + 1]) ? $id : null;
                if (!isset($emails[$id], $scores[$id]) || $scores[$id]['score'] < ($input['minimum'] ?? 1)) continue;
                $records[] = ['id' => $id, 'email' => $emails[$id], 'risk' => $scores[$id]];
                if (count($records) >= 20) break;
            }
        }
        $collecting = SubscribeIpBuffer::enabled();
        return response()->json(['data' => compact('date', 'enabled', 'collecting', 'records', 'next')])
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
        $query = DB::table(self::TABLE)
            ->where('ip', RiskControlService::normalizeIp($input['ip']))
            ->whereBetween('record_date', [$start, $end]);
        $total = (clone $query)->distinct()->count('user_id');
        $pages = max(1, (int)ceil($total / 10));
        $page = min($pages, (int)($input['page'] ?? 1));
        $records = $query->selectRaw('user_id, COUNT(DISTINCT CASE WHEN LENGTH(user_agent) > 0 THEN ua_hash END) AS agents, COUNT(DISTINCT CASE WHEN LENGTH(protocol) > 0 THEN protocol END) AS formats,
                COUNT(DISTINCT record_date) AS active_days, MIN(first_seen_at) AS first_seen,
                MAX(last_seen_at) AS last_seen, SUM(request_count) AS pulls')
            ->groupBy('user_id')->orderByDesc('last_seen')->orderBy('user_id')
            ->forPage($page, self::PAGE_SIZE)->get();
        return $this->accountPage($records, compact('total', 'page', 'pages', 'start', 'end'));
    }

    public function details(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate([
            'id' => 'required|integer|min:1',
            'days' => 'required_without:start|integer|between:1,365',
            'start' => 'required_with:end|date_format:Y-m-d',
            'end' => 'required_with:start|date_format:Y-m-d',
            'page' => 'required|integer|between:1,1000000',
            'ip' => 'nullable|ip',
            'date' => 'nullable|date_format:Y-m-d',
        ]);
        ['start' => $start, 'end' => $end, 'retention' => $retention] = $this->range($input);
        if (!User::whereKey($input['id'])->exists()) abort(404, '用户不存在');
        $now = new \DateTimeImmutable($end);
        $query = DB::table(self::TABLE)->where('user_id', $input['id']);
        $ip = RiskControlService::normalizeIp($input['ip'] ?? null);
        if ($ip === null) {
            if (isset($input['start'])) abort(422, '自定义日期需指定 IP');
            $selected = min($retention, (int)$input['days']);
            $periods = array_unique([1, min(7, $retention), min(30, $retention), $retention, $selected]);
            $overview = (clone $query)->whereBetween('record_date', [$now->modify('-' . ($retention - 1) . ' days')->format('Y-m-d'), $end]);
            foreach ($periods as $days) {
                $since = $now->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
                $overview->selectRaw("COUNT(DISTINCT CASE WHEN record_date >= ? THEN ip END) AS ips_{$days},
                    COALESCE(SUM(CASE WHEN record_date >= ? THEN request_count ELSE 0 END), 0) AS pulls_{$days}",
                    [$since, $since]);
            }
            $stats = $overview->first();
            $summary = [];
            foreach ($periods as $days) {
                $summary[$days] = ['ips' => (int)$stats->{"ips_$days"}, 'pulls' => (int)$stats->{"pulls_$days"}];
            }
            $total = $summary[$selected]['ips'];
            $query->whereBetween('record_date', [$start, $end])->groupBy('ip')
                ->selectRaw('ip, SUM(request_count) AS pulls, MIN(first_seen_at) AS first_seen,
                    MAX(last_seen_at) AS last_seen, COUNT(DISTINCT CASE WHEN LENGTH(user_agent) > 0 THEN ua_hash END) AS agents, COUNT(DISTINCT CASE WHEN LENGTH(protocol) > 0 THEN protocol END) AS formats')
                ->orderByDesc('last_seen')->orderBy('ip');
        } else {
            $range = DB::table(self::TABLE)->whereBetween('record_date', [$start, $end])->where('ip', $ip);
            $accounts = $range->distinct()->count('user_id');
            $query->where('ip', $ip)->whereBetween('record_date', [$start, $end]);
            if (!empty($input['date'])) {
                if ($input['date'] < $start || $input['date'] > $end) abort(422, '日期超出统计范围');
                $query->where('record_date', $input['date']);
            }
            $total = (clone $query)->count();
            $query->select(['record_date', 'user_agent', 'protocol', 'delivery', 'request_count', 'first_seen_at', 'last_seen_at'])
                ->orderByDesc('last_seen_at')->orderByDesc('id');
        }
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = min($pages, (int)$input['page']);
        $records = $query->forPage($page, self::PAGE_SIZE)->get();
        $data = compact('start', 'end', 'page', 'pages', 'total', 'records');
        $data['timezone'] = config('app.timezone');
        if ($ip === null) {
            $data['summary'] = $summary;
            $data['days'] = $selected;
            $data['info'] = $lookup->lookup($records->pluck('ip')->all());
        } else {
            foreach ($records as $record) {
                $record->delivery = $record->delivery === null ? null : json_decode($record->delivery, true);
            }
            $data['accounts'] = $accounts;
        }
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
