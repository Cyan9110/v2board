<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\SubscribeIpBuffer;
use App\Services\SubscribeIpScore;
use App\Http\Requests\Admin\UserFetch;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\Ticket;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\AccountIpScore;
use App\Services\AuthService;
use App\Services\ConnectionIpInfo;
use App\Services\UserIpBuffer;
use App\Services\LiveConnectionIps;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class UserController extends Controller
{
    public function resetSecret(Request $request)
    {
        $user = User::find($request->input('id'));
        if (!$user) abort(500, '用户不存在');
        $user->token = Helper::guid();
        $user->uuid = Helper::guid(true);
        return response([
            'data' => $user->save()
        ]);
    }

    private function filter(Request $request, $builder)
    {
        $filters = $request->input('filter');
        if ($filters) {
            foreach ($filters as $k => $filter) {
                if ($filter['condition'] === '模糊') {
                    $filter['condition'] = 'like';
                    $filter['value'] = "%{$filter['value']}%";
                }
                if ($filter['key'] === 'd' || $filter['key'] === 'transfer_enable') {
                    $filter['value'] = $filter['value'] * 1073741824;
                }
                if ($filter['key'] === 'invite_by_email') {
                    $user = User::where('email', $filter['condition'], $filter['value'])->first();
                    $inviteUserId = isset($user->id) ? $user->id : 0;
                    $builder->where('invite_user_id', $inviteUserId);
                    unset($filters[$k]);
                    continue;
                }
                if ($filter['key'] === 'plan_id' && $filter['value'] == 'null') {
                    $builder->whereNull('plan_id');
                    continue;
                }
                $builder->where($filter['key'], $filter['condition'], $filter['value']);
            }
        }
    }

    public function onlineIps(Request $request, ConnectionIpInfo $lookup)
    {
        $input = $request->validate([
            'after' => 'integer|min:0',
            'min_score' => 'integer|between:0,100',
            'mode' => 'in:all,multiple,city,province,country',
            'minimum' => 'integer|between:1,10000',
        ]);
        $now = time();
        $mode = $input['mode'] ?? 'multiple';
        $minimum = (int)($input['minimum'] ?? 1);
        $ids = LiveConnectionIps::candidates($now, (int)($input['after'] ?? 0));
        $records = $nodes = $info = [];
        $rules = AccountIpScore::rules();
        $history = $rules['enabled'] && \Illuminate\Support\Facades\Schema::hasTable('v2_user_ip_log');
        $today = date('Y-m-d', $now);
        $next = null;
        $scanned = 0;
        foreach (array_chunk(array_slice($ids, 0, 500), 100) as $batch) {
            $keys = array_map(static function ($id) { return 'ALIVE_IP_USER_' . $id; }, $batch);
            $snapshots = Cache::many($keys);
            $candidates = $addresses = [];
            foreach ($batch as $id) {
                $live = LiveConnectionIps::recent($snapshots['ALIVE_IP_USER_' . $id] ?? [], $now);
                if (count($live) < max($minimum, $mode === 'all' ? 1 : 2)) continue;
                $candidates[$id] = $live;
                $addresses += $live;
            }
            $details = $lookup->lookup(array_keys($addresses));
            $risks = $this->userRisks($candidates, $today, $rules, $history, $details);
            $emails = DB::table('v2_user')->whereIn('id', array_keys($candidates))->pluck('email', 'id');
            foreach ($batch as $id) {
                $scanned++;
                $next = $scanned < count($ids) ? $id : null;
                if (!isset($emails[$id])) continue;
                $live = $candidates[$id];
                $flags = LiveConnectionIps::flags($live, $details);
                if ($mode !== 'all' && !in_array($mode, $flags, true)) continue;
                $risk = $risks[$id] ?? null;
                if ($risk && $risk['score'] < ($input['min_score'] ?? 0)) continue;
                $records[] = ['id' => $id, 'email' => $emails[$id], 'live' => $live, 'flags' => $flags, 'risk' => $risk];
                $info += array_intersect_key($details, $live);
                foreach ($live as $reports) $nodes += $reports;
                if (count($records) >= 20) break 2;
            }
        }
        return response()->json(['data' => [
            'records' => $records, 'next' => $next, 'scanned' => $scanned, 'ip_info' => $info,
            'nodes' => $this->liveNodeLabels([$nodes]), 'timezone' => config('app.timezone'),
            'timestamp' => $now, 'window' => LiveConnectionIps::WINDOW, 'rules' => $rules,
        ]])->header('Cache-Control', 'private, no-store');
    }

    private const IP_NODE_TYPES = ['v2node', 'vmess', 'vless', 'trojan', 'anytls', 'tuic', 'hysteria', 'shadowsocks'];

    private function ipNodeLabels(array $groups): array
    {
        $labels = [];
        foreach ($groups as $type => $ids) {
            if (!in_array($type, self::IP_NODE_TYPES, true)) continue;
            $names = DB::table('v2_server_' . $type)->whereIn('id', array_values($ids))->pluck('name', 'id');
            foreach ($ids as $key => $id) {
                $labels[$key] = ($type === 'v2node' ? 'V2Node' : $type) . " #{$id} " . ($names[$id] ?? '（已删除）');
            }
        }
        return $labels;
    }

    private function liveNodeLabels(array $live): array
    {
        $groups = [];
        $pattern = '/^(' . implode('|', self::IP_NODE_TYPES) . ')([0-9]+)$/D';
        foreach ($live as $reports) {
            foreach ($reports as $key => $time) {
                if (preg_match($pattern, $key, $match)) $groups[$match[1]][$key] = (int)$match[2];
            }
        }
        return $this->ipNodeLabels($groups);
    }

    public function ipStats(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'days' => 'required|integer|between:0,365',
            'page' => 'required|integer|min:1|max:1000000',
        ]);
        $uid = (int)$data['id'];
        if (!User::whereKey($uid)->exists()) abort(404, '用户不存在');
        $now = now();
        $live = LiveConnectionIps::recent(Cache::get('ALIVE_IP_USER_' . $uid) ?? [], $now->timestamp);
        $retention = UserIpBuffer::retentionDays();
        $result = ['retention_days' => $retention, 'live' => $live, 'counts' => null, 'records' => [], 'page_size' => 10];
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_user_ip_log')) {
            $today = $now->toDateString();
            $week = $now->copy()->subDays(6)->toDateString();
            $month = $now->copy()->subDays(29)->toDateString();
            $start = $now->copy()->subDays($retention - 1)->toDateString();
            $query = DB::table('v2_user_ip_log')->where('user_id', $uid)
                ->whereBetween('record_date', [$start, $today]);
            $stats = (clone $query)->selectRaw(
                'COUNT(DISTINCT CASE WHEN record_date = ? THEN ip END) AS today_count,
                 COUNT(DISTINCT CASE WHEN record_date >= ? THEN ip END) AS week_count,
                 COUNT(DISTINCT CASE WHEN record_date >= ? THEN ip END) AS month_count,
                 COUNT(DISTINCT ip) AS retained_count', [$today, $week, $month]
            )->first();
            $result['counts'] = [1 => (int)$stats->today_count, 7 => (int)$stats->week_count, 30 => (int)$stats->month_count];
            $result['counts'][$retention] = (int)$stats->retained_count;
            $days = (int)$data['days'];
            if ($days && !isset($result['counts'][$days])) abort(422, '保存期限已变化，请重新打开 IP 统计');
            if ($days) {
                $result['records'] = $query->where('record_date', '>=', $now->copy()->subDays($days - 1)->toDateString())
                    ->selectRaw('ip, MIN(first_seen_at) AS first_seen, MAX(last_seen_at) AS last_seen,
                        SUM(report_count) AS reports, COUNT(DISTINCT node_type, node_id) AS nodes')
                    ->groupBy('ip')->orderByDesc('last_seen')->orderBy('ip')
                    ->forPage((int)$data['page'], $result['page_size'])->get();
            }
        }
        $showLive = (int)$data['days'] === 0 || !$result['counts'];
        $addresses = $showLive ? array_keys($live) : collect($result['records'])->pluck('ip')->all();
        $result['live_nodes'] = $showLive ? $this->liveNodeLabels($live) : [];
        $info = app(ConnectionIpInfo::class)->lookup(array_merge($addresses, array_keys($live)));
        $result['ip_info'] = array_intersect_key($info, array_flip($addresses));
        $result['live_flags'] = LiveConnectionIps::flags($live, $info);
        $result['risk'] = $this->userRisks([$uid => $live], $now->toDateString(), AccountIpScore::rules(),
            $result['counts'] !== null, $info)[$uid] ?? null;
        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function ipHistory(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'ip' => 'required|ip',
            'include_mapped' => 'boolean',
            'days' => 'required|integer|between:1,365',
            'page' => 'required|integer|min:1|max:1000000',
            'start' => 'required_with:end|date_format:Y-m-d',
            'end' => 'required_with:start|date_format:Y-m-d',
            'date' => 'nullable|date_format:Y-m-d',
            'node' => 'nullable|regex:/^[a-z0-9]{1,24}:[0-9]+$/D',
        ]);
        if (!User::whereKey($data['id'])->exists()) abort(404, '用户不存在');
        $today = now();
        $start = $today->copy()->subDays(min((int)$data['days'], UserIpBuffer::retentionDays()) - 1)->toDateString();
        $end = $data['end'] ?? $today->toDateString();
        if (isset($data['start'])) {
            if ($data['start'] < $start || $end > $today->toDateString() || $data['start'] > $end) {
                abort(422, '请选择有效的历史日期范围');
            }
            $start = $data['start'];
        }
        $query = DB::table('v2_user_ip_log')->where('user_id', $data['id'])
            ->whereIn('ip', UserIpBuffer::historyAddresses($data['ip'], !empty($data['include_mapped'])))
            ->whereBetween('record_date', [$start, $end]);

        $items = (clone $query)->distinct()->orderBy('node_type')->orderBy('node_id')
            ->get(['node_type', 'node_id']);
        $groups = [];
        foreach ($items as $item) {
            $groups[$item->node_type][$item->node_type . ':' . $item->node_id] = $item->node_id;
        }
        $nodes = $this->ipNodeLabels($groups);
        if (!empty($data['node'])) {
            [$type, $id] = explode(':', $data['node']);
            $query->where('node_type', $type)->where('node_id', $id);
        }
        if (!empty($data['date'])) $query->where('record_date', $data['date']);
        $total = (clone $query)->count();
        $pages = max(1, (int)ceil($total / 10));
        $page = min($pages, (int)$data['page']);
        $records = $query->orderByDesc('last_seen_at')->orderByDesc('id')->forPage($page, 10)
            ->get(['record_date', 'node_type', 'node_id', 'first_seen_at', 'last_seen_at', 'report_count']);
        return response()->json(['data' => [
            'nodes' => $nodes, 'records' => $records, 'total' => $total, 'page' => $page, 'pages' => $pages,
            'start' => $start, 'end' => $end, 'timezone' => config('app.timezone'),
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function userRisks(array $live, string $date, array $rules, bool $history, array $info = []): array
    {
        if (!$live || !$rules['enabled']) return [];
        // Keep both families in the connection views. Only score IPv4 addresses.
        foreach ($live as $id => $ips) {
            $live[$id] = array_filter($ips, static function ($ip) {
                return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            }, ARRAY_FILTER_USE_KEY);
        }
        $subscriptions = SubscribeIpScore::available($rules)
            ? SubscribeIpScore::batch(array_keys($live), $date, $rules) : [];
        $daily = $addresses = $risks = [];
        if ($history) {
            $rows = DB::table('v2_user_ip_log')->where('record_date', $date)->where('ip', 'not like', '%:%')
                ->whereIn('user_id', array_keys($live))->distinct()->get(['user_id', 'ip']);
            foreach ($rows as $row) $daily[$row->user_id][$row->ip] = true;
        }
        // A past address can establish a region change, never a concurrent connection.
        foreach ($live as $id => $ips) {
            $combined = $ips + ($daily[$id] ?? []);
            if (count($combined) > 1) $addresses += $combined;
        }
        $missing = array_keys(array_diff_key($addresses, $info));
        foreach (array_chunk($missing, 500) as $chunk) {
            $info += app(ConnectionIpInfo::class)->lookup($chunk);
        }
        foreach ($live as $id => $ips) {
            $saved = $daily[$id] ?? [];
            $flags = LiveConnectionIps::flags($ips + $saved, $info);
            $risks[$id] = AccountIpScore::evaluate(count($ips), $flags, $history ? count($saved) : null, $rules, $subscriptions[$id] ?? null);
        }
        return $risks;
    }

    private function orderByRisk($users, string $direction, int $now, array $rules, bool $history): void
    {
        $date = date('Y-m-d', $now);
        $groups = [];
        $online = array_fill_keys(LiveConnectionIps::candidates($now, 0), true);
        $ids = $online;
        if (SubscribeIpScore::available($rules)) {
            foreach (SubscribeIpScore::candidates($date, $rules)->pluck('user_id') as $id) $ids[(int)$id] = true;
        }
        if ($history) {
            // Offline users need at least two addresses for a region change, or the first daily tier.
            $eligible = DB::table('v2_user_ip_log')->where('record_date', $date)->where('ip', 'not like', '%:%')->groupBy('user_id')
                ->havingRaw('COUNT(DISTINCT ip) >= ?', [min(2, $rules['today1'])])->pluck('user_id');
            foreach ($eligible as $id) $ids[(int)$id] = true;
        }
        foreach (array_chunk(array_keys($ids), 250) as $batch) {
            $keys = [];
            foreach ($batch as $id) {
                if (isset($online[$id])) $keys[] = 'ALIVE_IP_USER_' . $id;
            }
            $snapshots = $keys ? Cache::many($keys) : [];
            $live = [];
            foreach ($batch as $id) {
                $live[$id] = LiveConnectionIps::recent($snapshots['ALIVE_IP_USER_' . $id] ?? [], $now);
            }
            foreach ($this->userRisks($live, $date, $rules, $history) as $id => $risk) {
                if ($risk['score']) $groups[$risk['score']][] = (int)$id;
            }
        }
        $sql = '0';
        if ($groups) {
            $sql = 'CASE';
            foreach ($groups as $points => $ids) {
                $sql .= ' WHEN v2_user.id IN (' . implode(',', $ids) . ') THEN ' . (int)$points;
            }
            $sql .= ' ELSE 0 END';
        }
        $users->selectRaw("$sql AS risk_score")->orderBy('risk_score', $direction);
    }

    public function fetch(UserFetch $request)
    {
        $current = $request->input('current') ? $request->input('current') : 1;
        $pageSize = $request->input('pageSize') >= 10 ? $request->input('pageSize') : 10;
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $request->input('sort') ? $request->input('sort') : 'created_at';
        $userModel = User::select(
            DB::raw('*'),
            DB::raw('(u+d) as total_used')
        );
        $this->filter($request, $userModel);
        $total = $userModel->count();
        $today = now();
        $days = min(30, UserIpBuffer::retentionDays());
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_user_ip_log')) {
            $counts = DB::table('v2_user_ip_log')
                ->whereBetween('record_date', [$today->copy()->subDays($days - 1)->toDateString(), $today->toDateString()]);
            if ($sort === 'connection_ips') {
                // Aggregate before pagination and retain users with no history.
                $counts->selectRaw('user_id AS ip_uid, COUNT(DISTINCT ip) AS ip_total')->groupBy('user_id');
                $userModel->leftJoinSub($counts, 'ip_counts', 'ip_counts.ip_uid', '=', 'v2_user.id')
                    ->select('v2_user.*', DB::raw('(u+d) as total_used'), DB::raw('COALESCE(ip_counts.ip_total, 0) AS connection_ip_count'));
            }
        }
        $sortSubscriptions = in_array($sort, ['subscribe_ip_count', 'subscribe_request_count'], true);
        $subscriptionDays = min(30, SubscribeIpBuffer::retentionDays());
        $subscriptions = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_user_subscribe_ip_log')) {
            $subscriptions = DB::table('v2_user_subscribe_ip_log')
                ->whereBetween('record_date', [$today->copy()->subDays($subscriptionDays - 1)->toDateString(), $today->toDateString()])
                ->selectRaw('user_id AS sub_uid, COUNT(DISTINCT ip) AS ip_total, SUM(request_count) AS pull_total')
                ->groupBy('user_id');
        }
        $rules = AccountIpScore::rules();
        $now = $today->timestamp;
        if ($sortSubscriptions) {
            if ($subscriptions) {
                $userModel->leftJoinSub($subscriptions, 'sub_counts', 'sub_counts.sub_uid', '=', 'v2_user.id')
                    ->select('v2_user.*', DB::raw('(u+d) as total_used'))
                    ->selectRaw('COALESCE(sub_counts.ip_total, 0) AS subscribe_ip_count,
                        COALESCE(sub_counts.pull_total, 0) AS subscribe_request_count')
                    ->orderBy($sort, $sortType);
            }
            $userModel->orderByDesc('v2_user.id');
        } elseif ($sort === 'risk_score') {
            if ($rules['enabled']) $this->orderByRisk($userModel, $sortType, $now, $rules, isset($counts));
            $userModel->orderByDesc('v2_user.id');
        } elseif ($sort === 'connection_ips') {
            if (isset($counts)) $userModel->orderBy('connection_ip_count', $sortType);
            $userModel->orderByDesc('v2_user.id');
        } else {
            $userModel->orderBy($sort, $sortType);
        }
        $res = $userModel->forPage($current, $pageSize)->get();
        $res->makeVisible('last_login_ip');
        // For other sorts, aggregate only the current page in one query.
        $pageSubscriptions = [];
        if ($subscriptions && !$sortSubscriptions && $res->isNotEmpty()) {
            $pageSubscriptions = $subscriptions->whereIn('user_id', $res->modelKeys())->get()->keyBy('sub_uid');
        }
        $pageCounts = [];
        if (isset($counts) && $sort !== 'connection_ips' && $res->isNotEmpty()) {
            $pageCounts = $counts->whereIn('user_id', $res->modelKeys())->groupBy('user_id')
                ->selectRaw('user_id, COUNT(DISTINCT ip) AS ip_total')->pluck('ip_total', 'user_id');
        }
        $keys = [];
        foreach ($res as $user) $keys[] = 'ALIVE_IP_USER_' . $user->id;
        $snapshots = $keys ? Cache::many($keys) : [];
        $risks = [];
        if ($rules['enabled'] && $res->isNotEmpty() && $sort !== 'risk_score') {
            $live = [];
            foreach ($res as $user) {
                $live[$user->id] = LiveConnectionIps::recent($snapshots['ALIVE_IP_USER_' . $user->id] ?? [], $now);
            }
            $risks = $this->userRisks($live, $today->toDateString(), $rules, isset($counts));
        }
        $plan = Plan::get();
        for ($i = 0; $i < count($res); $i++) {
            for ($k = 0; $k < count($plan); $k++) {
                if ($plan[$k]['id'] == $res[$i]['plan_id']) {
                    $res[$i]['plan_name'] = $plan[$k]['name'];
                }
            }
            //统计在线设备
            $countalive = 0;
            $ips = [];
            $ips_array = $snapshots['ALIVE_IP_USER_' . $res[$i]['id']] ?? [];
            $res[$i]['connection_ip_count'] = isset($counts)
                ? (int)($res[$i]['connection_ip_count'] ?? $pageCounts[$res[$i]['id']] ?? 0) : null;
            $res[$i]['connection_ip_days'] = $days;
            $sub = $pageSubscriptions[$res[$i]['id']] ?? null;
            $res[$i]['subscribe_ip_days'] = $subscriptionDays;
            $res[$i]['subscribe_ip_count'] = $subscriptions
                ? (int)($res[$i]['subscribe_ip_count'] ?? $sub->ip_total ?? 0) : null;
            $res[$i]['subscribe_request_count'] = $subscriptions
                ? (int)($res[$i]['subscribe_request_count'] ?? $sub->pull_total ?? 0) : null;
            $score = $rules['enabled'] ? (int)($res[$i]['risk_score'] ?? $risks[$res[$i]['id']]['score'] ?? 0) : null;
            $res[$i]['risk_score'] = $score;
            $res[$i]['risk_level'] = $score === null ? null : AccountIpScore::level($score, $rules);
            $res[$i]['connection_ips'] = LiveConnectionIps::recent($ips_array, $now);
            if ($ips_array) {
                $countalive = $ips_array['alive_ip'];
                foreach($ips_array as $nodetypeid => $data) {
                    if (!is_int($data) && isset($data['aliveips'])) {
                        foreach($data['aliveips'] as $ip_NodeId) {
                            $ip = explode("_", $ip_NodeId)[0];
                            $ips[] = $ip . '_' . $nodetypeid;
                        }
                    }
                }
            }
            $res[$i]['alive_ip'] = $countalive;
            $res[$i]['ips'] = implode(', ', $ips);
            $res[$i]['subscribe_url'] = Helper::getSubscribeUrl($res[$i]['token']);
        }
        return response([
            'data' => $res,
            'total' => $total
        ]);
    }

    public function getUserInfoById(Request $request)
    {
        if (empty($request->input('id'))) {
            abort(500, '参数错误');
        }
        $user = User::find($request->input('id'));
        if ($user->invite_user_id) {
            $user['invite_user'] = User::find($user->invite_user_id);
        }
        return response([
            'data' => $user
        ]);
    }

    public function update(UserUpdate $request)
    {
        $params = $request->validated();
        $user = User::find($request->input('id'));
        if (!$user) {
            abort(500, '用户不存在');
        }
        if (User::where('email', $params['email'])->first() && $user->email !== $params['email']) {
            abort(500, '邮箱已被使用');
        }
        foreach (['token' => 'Token', 'uuid' => 'UUID'] as $field => $label) {
            if (isset($params[$field]) && $params[$field] !== $user->{$field}
                && User::where($field, $params[$field])->where('id', '<>', $user->id)->exists()) {
                abort(422, $label . ' 已被使用');
            }
        }
        if (isset($params['password'])) {
            $params['password'] = password_hash($params['password'], PASSWORD_DEFAULT);
            $params['password_algo'] = NULL;
        } else {
            unset($params['password']);
        }
        if (isset($params['plan_id'])) {
            $plan = Plan::find($params['plan_id']);
            if (!$plan) {
                abort(500, '订阅计划不存在');
            }
            $params['group_id'] = $plan->group_id;
        } else {
            $params['group_id'] = null;
        }
        if ($request->input('invite_user_email')) {
            $inviteUser = User::where('email', $request->input('invite_user_email'))->first();
            if ($inviteUser) {
                $params['invite_user_id'] = $inviteUser->id;
            }
        } else {
            $params['invite_user_id'] = null;
        }

        if (isset($params['banned']) && (int)$params['banned'] === 1) {
            $authService = new AuthService($user);
            $authService->removeAllSession();
        }

        try {
            $user->update($params);
        } catch (\Exception $e) {
            abort(500, '保存失败');
        }
        return response([
            'data' => true
        ]);
    }

    public function dumpCSV(Request $request)
    {
        $userModel = User::orderBy('id', 'asc');
        $this->filter($request, $userModel);
        $res = $userModel->get();
        $plan = Plan::get();
        for ($i = 0; $i < count($res); $i++) {
            for ($k = 0; $k < count($plan); $k++) {
                if ($plan[$k]['id'] == $res[$i]['plan_id']) {
                    $res[$i]['plan_name'] = $plan[$k]['name'];
                }
            }
        }

        $data = "邮箱,余额,推广佣金,总流量,设备数限制,剩余流量,套餐到期时间,订阅计划,订阅地址\r\n";
        foreach($res as $user) {
            $expireDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
            $balance = $user['balance'] / 100;
            $commissionBalance = $user['commission_balance'] / 100;
            $transferEnable = $user['transfer_enable'] ? $user['transfer_enable'] / 1073741824 : 0;
            $deviceLimit = $user['devce_limit'] ? $user['devce_limit'] : NULL;
            $notUseFlow = (($user['transfer_enable'] - ($user['u'] + $user['d'])) / 1073741824) ?? 0;
            $planName = $user['plan_name'] ?? '无订阅';
            $subscribeUrl =  Helper::getSubscribeUrl($user['token']);
            $data .= "{$user['email']},{$balance},{$commissionBalance},{$transferEnable}, {$deviceLimit}, {$notUseFlow},{$expireDate},{$planName},{$subscribeUrl}\r\n";

        }
        echo "\xEF\xBB\xBF" . $data;
    }

    public function generate(UserGenerate $request)
    {
        if ($request->input('email_prefix')) {
            if ($request->input('plan_id')) {
                $plan = Plan::find($request->input('plan_id'));
                if (!$plan) {
                    abort(500, '订阅计划不存在');
                }
            }
            $user = [
                'email' => $request->input('email_prefix') . '@' . $request->input('email_suffix'),
                'plan_id' => isset($plan->id) ? $plan->id : NULL,
                'group_id' => isset($plan->group_id) ? $plan->group_id : NULL,
                'transfer_enable' => isset($plan->transfer_enable) ? $plan->transfer_enable * 1073741824 : 0,
                'device_limit' => isset($plan->device_limit) ? $plan->device_limit : NULL,
                'expired_at' => $request->input('expired_at') ?? NULL,
                'uuid' => Helper::guid(true),
                'token' => Helper::guid()
            ];
            if (User::where('email', $user['email'])->first()) {
                abort(500, '邮箱已存在于系统中');
            }
            $user['password'] = password_hash($request->input('password') ?? $user['email'], PASSWORD_DEFAULT);
            if (!User::create($user)) {
                abort(500, '生成失败');
            }
            return response([
                'data' => true
            ]);
        }
        if ($request->input('generate_count')) {
            $this->multiGenerate($request);
        }
    }

    private function multiGenerate(Request $request)
    {
        if ($request->input('plan_id')) {
            $plan = Plan::find($request->input('plan_id'));
            if (!$plan) {
                abort(500, '订阅计划不存在');
            }
        }
        $users = [];
        for ($i = 0;$i < $request->input('generate_count');$i++) {
            $user = [
                'email' => Helper::randomChar(6) . '@' . $request->input('email_suffix'),
                'plan_id' => isset($plan->id) ? $plan->id : NULL,
                'group_id' => isset($plan->group_id) ? $plan->group_id : NULL,
                'transfer_enable' => isset($plan->transfer_enable) ? $plan->transfer_enable * 1073741824 : 0,
                'device_limit' => isset($plan->device_limit) ? $plan->device_limit : NULL,
                'expired_at' => $request->input('expired_at') ?? NULL,
                'uuid' => Helper::guid(true),
                'token' => Helper::guid(),
                'created_at' => time(),
                'updated_at' => time()
            ];
            $user['password'] = password_hash($request->input('password') ?? $user['email'], PASSWORD_DEFAULT);
            array_push($users, $user);
        }
        DB::beginTransaction();
        if (!User::insert($users)) {
            DB::rollBack();
            abort(500, '生成失败');
        }
        DB::commit();
        $data = "账号,密码,过期时间,UUID,创建时间,订阅地址\r\n";
        foreach($users as $user) {
            $expireDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
            $createDate = date('Y-m-d H:i:s', $user['created_at']);
            $password = $request->input('password') ?? $user['email'];
            $subscribeUrl = Helper::getSubscribeUrl($user['token']);
            $data .= "{$user['email']},{$password},{$expireDate},{$user['uuid']},{$createDate},{$subscribeUrl}\r\n";
        }
        echo $data;
    }

    public function sendMail(UserSendMail $request)
    {
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $request->input('sort') ? $request->input('sort') : 'created_at';
        $builder = User::orderBy($sort, $sortType);
        $this->filter($request, $builder);
        foreach ($builder->cursor() as $user) {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => $request->input('subject'),
                'template_name' => 'notify',
                'template_value' => [
                    'name' => config('v2board.app_name', 'V2Board'),
                    'url' => config('v2board.app_url'),
                    'content' => $request->input('content')
                ]
            ], 'send_email_mass');
        }

        return response([
            'data' => true
        ]);
    }

    public function ban(Request $request)
    {
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $request->input('sort') ? $request->input('sort') : 'created_at';
        $builder = User::orderBy($sort, $sortType);
        $this->filter($request, $builder);
        try {
            $builder->each(function ($user){
                $authService = new AuthService($user);
                $authService->removeAllSession();
            });
            $builder->update([
                'banned' => 1
            ]);
        } catch (\Exception $e) {
            abort(500, '处理失败');
        }

        return response([
            'data' => true
        ]);
    }

    public function allDel(Request $request)
    {
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $request->input('sort') ? $request->input('sort') : 'created_at';
        $builder = User::orderBy($sort, $sortType);
        $this->filter($request, $builder);

        DB::beginTransaction();
        try {
            $builder->each(function ($user){
                $authService = new AuthService($user);
                $authService->removeAllSession();
                Order::where('user_id', $user->id)->delete();
                InviteCode::where('user_id', $user->id)->delete();
                $tickets = Ticket::where('user_id', $user->id)->get();
                foreach($tickets as $ticket) {
                    TicketMessage::where('ticket_id', $ticket->id)->delete();
                }
                Ticket::where('user_id', $user->id)->delete();
                User::where('invite_user_id', $user->id)->update(['invite_user_id' => null]);
            });
            $builder->delete();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, '批量删除用户信息失败');
        }  

        return response([
            'data' => true
        ]);
    }

    public function delUser(Request $request)
    {
        $user = User::find($request->input('id'));
        if (!$user) {
            abort(500, '用户不存在');
        }
        DB::beginTransaction();
        try {
            $authService = new AuthService($user);
            $authService->removeAllSession();
            Order::where('user_id', $request->input('id'))->delete();
            User::where('invite_user_id', $request->input('id'))->update(['invite_user_id' => null]);
            InviteCode::where('user_id', $request->input('id'))->delete();
            
            $tickets = Ticket::where('user_id', $request->input('id'))->get();
            foreach($tickets as $ticket) {
                TicketMessage::where('ticket_id', $ticket->id)->delete();
            }
            Ticket::where('user_id', $request->input('id'))->delete();
    
            $user->delete();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, '删除用户失败');
        }

        return response([
            'data' => true
        ]);
    }
}
