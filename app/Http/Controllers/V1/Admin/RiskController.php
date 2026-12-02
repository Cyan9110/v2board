<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\RiskControlService;
use App\Services\RiskIpScore;
use App\Services\SubscribeAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RiskController extends Controller
{
    public function fetch(Request $request)
    {
        $this->checkEnabled();
        $filters = $request->validate([
            'email' => 'nullable|string|max:255',
            'user_id' => 'nullable|integer|min:1',
            'ip' => 'nullable|ip',
            'source' => 'nullable|in:auto,manual',
            'type' => 'nullable|in:ip,token',
        ]);
        $query = DB::table('v2_risk_ban as ban')->leftJoin('v2_user as user', 'user.id', '=', 'ban.user_id')
            ->whereNull('ban.deleted_at');
        foreach (['email' => 'user.email', 'user_id' => 'ban.user_id', 'source' => 'ban.source', 'type' => 'ban.type', 'ip' => 'ban.target'] as $key => $column) {
            if (!empty($filters[$key])) {
                $query->where($column, $key === 'ip' ? RiskControlService::normalizeIp($filters[$key]) : $filters[$key]);
            }
        }

        $rows = $query->select(
            'ban.id', 'ban.type', 'ban.user_id', 'user.email', 'ban.source', 'ban.reason',
            'ban.created_at', 'ban.expires_at', 'ban.released_at', 'ban.created_by', 'ban.released_by',
            'ban.target', 'user.token', 'ban.dynamic', 'ban.metadata'
        )->selectRaw("CASE WHEN ban.type = 'ip' THEN ban.target ELSE NULL END AS ip")
            ->orderByDesc('ban.id')->paginate(30);
        $rows->getCollection()->transform(function ($row) {
            $current = $row->type === 'token' && $row->token
                && hash_equals($row->target, RiskControlService::tokenKey($row->token));
            $row->token = $current ? $row->token : null;
            $row->dynamic = (bool)$row->dynamic;
            $row->metadata = json_decode($row->metadata ?? '{}', true);
            $row->another_active_ban = RiskControlService::active()->where('type', $row->type)
                ->where('target', $row->target)->where('id', '<>', $row->id)->exists();
            unset($row->target);
            return $row;
        });
        $rules = RiskControlService::settings();
        $reputation = null;
        if (!empty($filters['ip'])) {
            $ip = RiskControlService::normalizeIp($filters['ip']);
            $state = (new RiskIpScore())->find($ip);
            $score = (int)($state->score ?? RiskIpScore::INITIAL);
            $trusted = in_array($ip, RiskControlService::ipList($rules['ip_allow']), true);
            $blocked = RiskControlService::blocked('ip', $ip);
            $reputation = [
                'ip' => $ip, 'score' => $score,
                'last_reason' => $state->last_reason ?? null,
                'last_violation_at' => $state->last_violation_at ?? null,
                'next_recovery_at' => $state->next_recovery_at ?? null,
                'status' => $blocked ? 'banned' : ($trusted ? 'trusted'
                    : ($score < RiskIpScore::ALLOW && $rules['mode'] === 'enforce' ? 'low_score' : 'normal')),
            ];
        }
        return response()->json(['data' => [
            'rules' => $rules,
            'bans' => $rows,
            'reputation' => $reputation,
            'mmdb_status' => RiskControlService::mmdbStatus(),
        ]])->header('Cache-Control', 'no-store');
    }

    public function ban(Request $request)
    {
        $this->checkEnabled();
        $data = $request->validate([
            'type' => 'required|in:token,ip',
            'account' => 'required_if:type,token|nullable|string|max:255',
            'ip' => 'required_if:type,ip|nullable|ip',
            'minutes' => 'required|integer|min:1|max:259200',
            'reason' => 'required|string|max:255',
        ]);

        $userId = null;
        if ($data['type'] === 'token') {
            $account = $data['account'];
            $user = User::where(ctype_digit($account) ? 'id' : 'email', $account)->first(['id', 'token']);
            if (!$user || !is_string($user->token) || strlen($user->token) < 32) {
                abort(422, '找不到用户或用户没有有效的订阅 Token');
            }
            $target = RiskControlService::tokenKey($user->token);
            $userId = $user->id;
        } else {
            $target = RiskControlService::normalizeIp($data['ip']);
        }

        $now = time();
        DB::table('v2_risk_ban')->insert([
            'type' => $data['type'], 'target' => $target, 'user_id' => $userId,
            'source' => 'manual', 'reason' => $data['reason'], 'created_by' => $request->user['id'],
            'created_at' => $now, 'expires_at' => $now + $data['minutes'] * 60,
        ]);

        return response()->json(['data' => true]);
    }

    public function release(Request $request)
    {
        $this->checkEnabled();
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $query = RiskControlService::active()->where('id', $data['id']);
        $ban = $query->first();
        if (!$ban) {
            return response()->json(['data' => false]);
        }
        if ($ban->type === 'ip' && $ban->dynamic) {
            return response()->json(['data' => (new RiskIpScore())->resetAndRelease(
                $ban->target, (int)$ban->id, (int)$request->user['id']
            )]);
        }
        $changed = $query->update([
            'released_at' => time(), 'released_by' => $request->user['id'],
        ]);
        return response()->json(['data' => (bool)$changed]);
    }

    public function delete(Request $request)
    {
        $this->checkEnabled();
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $now = time();
        $deleted = DB::table('v2_risk_ban')->where('id', $data['id'])->whereNull('deleted_at')
            ->where(function ($query) use ($now) {
                $query->whereNotNull('released_at')->orWhere(function ($query) use ($now) {
                    $query->where('dynamic', false)->where('expires_at', '<=', $now);
                });
            })->update(['deleted_at' => $now]);
        if (!$deleted) {
            abort(409, '记录已删除、不存在或封禁仍在生效');
        }
        return response()->json(['data' => true]);
    }

    public function saveRules(Request $request)
    {
        $this->checkEnabled();
        $validation = [
            'mode' => 'required|in:observe,enforce',
            'allowlist_only' => 'required|boolean',
            'ip_allow' => 'nullable|string|max:16384',
        ];
        foreach (RiskControlService::UA_FIELDS as $field) {
            $validation[$field] = 'nullable|string|max:8192';
        }
        $data = $request->validate($validation);
        foreach (RiskControlService::UA_FIELDS as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $data[$field] = $data[$field] ?? '';
            foreach (SubscribeAccessService::userAgentExpressions($data[$field]) as $line => $expression) {
                $pattern = SubscribeAccessService::userAgentPattern($expression);
                if (!$pattern || @preg_match($pattern, '') === false) {
                    abort(422, "UA 规则 {$field} 第 " . ($line + 1) . ' 行格式无效');
                }
            }
        }
        if (array_key_exists('ip_allow', $data)) {
            $data['ip_allow'] = $data['ip_allow'] ?? '';
            foreach (preg_split('/\R/', $data['ip_allow']) as $line => $ip) {
                $ip = trim($ip);
                if ($ip !== '' && $ip[0] !== '#' && !RiskControlService::normalizeIp($ip)) {
                    abort(422, 'IP 特赦名单第 ' . ($line + 1) . ' 行格式无效');
                }
            }
        }
        DB::transaction(function () use ($request, $data) {
            DB::table('v2_risk_settings')->insertOrIgnore(['key' => 'rules', 'value' => '{}']);
            $query = DB::table('v2_risk_settings')->where('key', 'rules');
            $query->lockForUpdate()->first();
            $rules = json_encode($data + RiskControlService::settings(), JSON_THROW_ON_ERROR);
            if (strlen($rules) > 60000) {
                abort(422, '规则总长度超过限制');
            }
            $query->update(['value' => $rules]);
            DB::table('v2_risk_rule_audit')->insert([
                'user_id' => $request->user['id'], 'rules' => $rules, 'created_at' => time(),
            ]);
        }, 3);
        return response()->json(['data' => true]);
    }

    public function testRules(Request $request, RiskControlService $risk)
    {
        $this->checkEnabled();
        $data = $request->validate([
            'user_agent' => 'nullable|string|max:2048',
            'ip' => 'nullable|ip',
        ]);
        return response()->json(['data' => $risk->evaluate(
            $data['ip'] ?? null, $data['user_agent'] ?? '', RiskControlService::settings()
        )]);
    }

    private function checkEnabled(): void
    {
        if (!config('risk.enabled')) {
            abort(503, '风控未启用');
        }
    }
}
