<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ConnectionIpInfo;
use App\Services\SubscribeIpBuffer;
use App\Services\UserIpBuffer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class IpComparisonController extends Controller
{
    public function fetch(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate([
            'account' => 'required|string|max:255',
            'days' => 'integer|between:1,365',
            'start' => 'required_with:end|date_format:Y-m-d',
            'end' => 'required_with:start|date_format:Y-m-d',
            'family' => 'nullable|in:4,6',
            'mode' => 'in:all,both,subscription,connection,same_day',
            'page' => 'integer|between:1,1000000',
        ]);
        if (!Schema::hasTable('v2_user_ip_log') || !Schema::hasTable('v2_user_subscribe_ip_log')) {
            abort(422, '请先完成连接 IP 和订阅 IP 数据库迁移');
        }
        $key = trim($input['account']);
        $user = User::where(ctype_digit($key) ? 'id' : 'email', $key)->first(['id', 'email']);
        if (!$user) abort(404, '找不到该用户，请填写用户 ID 或完整邮箱');

        $now = now();
        $retention = min(UserIpBuffer::retentionDays(), SubscribeIpBuffer::retentionDays());
        $earliest = $now->copy()->subDays($retention - 1)->toDateString();
        $today = $now->toDateString();
        $requested = $input['start'] ?? $now->copy()->subDays(($input['days'] ?? 30) - 1)->toDateString();
        $start = max($requested, $earliest);
        $end = $input['end'] ?? $today;
        if ($start > $end || $end > $today) abort(422, "请选择 {$earliest} 至 {$today} 内的日期");
        $clipped = $requested < $start;

        // The connection buffer can retain IPv4-mapped IPv6 literals. Subscription IPs are normalized.
        $address = "CASE WHEN ip LIKE '::ffff:%.%.%.%' THEN SUBSTRING(ip, 8) ELSE ip END";
        $pulls = DB::table('v2_user_subscribe_ip_log')->where('user_id', $user->id)
            ->whereBetween('record_date', [$start, $end])
            ->selectRaw('ip AS address, record_date, request_count AS pulls, 0 AS reports,
                first_seen_at AS pull_first, last_seen_at AS pull_last, NULL AS node_first, NULL AS node_last');
        $nodes = DB::table('v2_user_ip_log')->where('user_id', $user->id)
            ->whereBetween('record_date', [$start, $end])
            ->selectRaw("$address AS address, record_date, 0 AS pulls, report_count AS reports,
                NULL AS pull_first, NULL AS pull_last, first_seen_at AS node_first, last_seen_at AS node_last");

        // Aggregate the union, never join raw UA and node rows (that multiplies both counts).
        $daily = DB::query()->fromSub($pulls->unionAll($nodes), 'events')
            ->groupBy('address', 'record_date')
            ->selectRaw('address, record_date, SUM(pulls) AS pulls, SUM(reports) AS reports,
                MIN(pull_first) AS pull_first, MAX(pull_last) AS pull_last,
                MIN(node_first) AS node_first, MAX(node_last) AS node_last');
        if (isset($input['family'])) $daily->where('address', $input['family'] == 6 ? 'like' : 'not like', '%:%');
        $byIp = DB::query()->fromSub($daily, 'daily_ips')->groupBy('address')
            ->selectRaw('address AS ip, SUM(pulls) AS pulls, SUM(reports) AS reports,
                SUM(CASE WHEN pulls > 0 AND reports > 0 THEN 1 ELSE 0 END) AS shared_days,
                MIN(pull_first) AS pull_first, MAX(pull_last) AS pull_last,
                MIN(node_first) AS node_first, MAX(node_last) AS node_last');
        $query = DB::query()->fromSub($byIp, 'ip_totals');
        $summary = (clone $query)->selectRaw('COUNT(*) AS total,
            COUNT(CASE WHEN pulls > 0 AND reports > 0 THEN 1 END) AS matched,
            COUNT(CASE WHEN reports = 0 THEN 1 END) AS only_pulls,
            COUNT(CASE WHEN pulls = 0 THEN 1 END) AS only_nodes,
            COUNT(CASE WHEN shared_days > 0 THEN 1 END) AS shared')->first();
        $counts = [
            'all' => (int)$summary->total, 'both' => (int)$summary->matched,
            'subscription' => (int)$summary->only_pulls, 'connection' => (int)$summary->only_nodes,
            'same_day' => (int)$summary->shared,
        ];
        $mode = $input['mode'] ?? 'all';
        if ($mode === 'both') $query->where('pulls', '>', 0)->where('reports', '>', 0);
        if ($mode === 'subscription') $query->where('reports', 0);
        if ($mode === 'connection') $query->where('pulls', 0);
        if ($mode === 'same_day') $query->where('shared_days', '>', 0);
        $pages = max(1, (int)ceil($counts[$mode] / 10));
        $page = min($pages, (int)($input['page'] ?? 1));
        $records = $query->orderByRaw('GREATEST(COALESCE(pull_last, 0), COALESCE(node_last, 0)) DESC')
            ->orderBy('ip')->forPage($page, 10)->get();
        $info = $lookup->lookup($records->pluck('ip')->all());
        $data = compact('start', 'end', 'clipped', 'retention', 'counts', 'mode', 'page', 'pages', 'records', 'info');
        $data['account'] = ['id' => $user->id, 'email' => $user->email];
        $data['timezone'] = config('app.timezone');
        $data['collecting'] = SubscribeIpBuffer::enabled();
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
