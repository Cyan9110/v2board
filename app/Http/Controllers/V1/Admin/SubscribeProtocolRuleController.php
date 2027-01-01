<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ServerService;
use App\Services\SubscribeEntryService;
use App\Services\UserService;
use App\Services\SubscribeAccessService;
use App\Services\SubscribeProtocolService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubscribeProtocolRuleController extends Controller
{
    private function rules()
    {
        return DB::table('v2_subscribe_protocol_rule');
    }

    public function fetch()
    {
        $rows = $this->rules()->orderBy('sort')->orderBy('id')->get();
        foreach ($rows as $row) {
            $row->entries = SubscribeEntryService::decode($row->entries ?? null);
            $protocols = json_decode($row->protocols);
            $row->protocols = is_array($protocols) ? array_values(array_filter($protocols, 'is_string')) : [];
        }
        return response(['data' => [
            'rules' => $rows,
            'enabled' => SubscribeProtocolService::enabled(),
            'defaults' => SubscribeProtocolService::defaults(),
        ]]);
    }

    public function preview(Request $request)
    {
        $data = $request->validate([
            'ua' => 'nullable|string|max:2048',
            'flag' => 'nullable|string|max:128',
            'account' => 'nullable|string|max:255',
            'app' => 'sometimes|boolean',
        ]);
        $account = trim($data['account'] ?? '');
        $servers = null;
        if ($account !== '') {
            $user = User::where(ctype_digit($account) ? 'id' : 'email', $account)->first();
            if (!$user) abort(404, '未找到对应用户，请检查用户 ID 或邮箱。');
            if (!(new UserService())->isAvailable($user)) {
                abort(422, '该账户当前不可用，请检查封禁状态、套餐及到期时间。');
            }
            $servers = (new ServerService())->getAvailableServers($user);
        }

        $result = (new SubscribeProtocolService())->preview(
            $data['ua'] ?? '', $data['flag'] ?? null, $servers, !empty($data['app'])
        );
        $result['user_id'] = $user->id ?? null;
        return response(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'id' => 'sometimes|required|integer|min:1',
            'name' => 'required|string|max:128',
            'ua_regex' => 'required|string|max:2048',
            'entries' => 'sometimes|array|max:500',
            'protocols' => 'required|array|min:1|max:8',
            'protocols.*' => 'required|string|distinct|in:' . implode(',', SubscribeProtocolService::PROTOCOLS),
            'fallback' => 'required|boolean',
            'enable' => 'required|boolean',
            'sort' => 'required|integer|min:0|max:4294967295',
        ], [
            'protocols.*.*' => '请选择有效且不重复的协议。',
            'protocols.*' => '请至少选择一种协议。',
            'name.*' => '请填写规则名称，最多 128 个字符。',
            'ua_regex.*' => '请填写 UA 正则，最多 2048 个字符。',
            'sort.*' => '优先级必须为 0 至 4294967295 的整数。',
        ]);
        foreach (SubscribeAccessService::userAgentExpressions($data['ua_regex']) as $line => $expression) {
            $pattern = SubscribeAccessService::userAgentPattern($expression);
            if ($pattern === null || @preg_match($pattern, '') === false) {
                abort(422, sprintf('第 %d 行 UA 正则无效，请填写不带分隔符的正则正文。', $line + 1));
            }
        }
        if (isset($data['entries'])) {
            try {
                $entries = SubscribeEntryService::normalize($data['entries']);
            } catch (\InvalidArgumentException $error) {
                abort(422, $error->getMessage());
            }
            foreach ($entries as $entry) {
                if ($entry['protocol'] !== '' && !in_array($entry['protocol'], $data['protocols'], true)) {
                    abort(422, '入口映射的协议必须在本规则的下发协议中勾选。');
                }
            }
            $data['entries'] = $entries ? json_encode($entries, JSON_THROW_ON_ERROR) : null;
        }
        $id = $data['id'] ?? null;
        unset($data['id']);
        $data['name'] = trim($data['name']);
        $data['protocols'] = json_encode(array_values($data['protocols']));
        $data['updated_at'] = time();
        if ($id === null) {
            $data['created_at'] = $data['updated_at'];
            $this->rules()->insert($data);
        } else {
            $this->updateRule((int)$id, $data);
        }
        return $this->fetch();
    }

    private function updateRule(int $id, array $values)
    {
        $rule = $this->rules()->where('id', $id);
        if (!$rule->update($values) && !$rule->exists()) {
            abort(404, '规则已不存在，请刷新列表。');
        }
    }

    public function toggle(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|min:1', 'enable' => 'required|boolean']);
        $this->updateRule((int)$data['id'], ['enable' => $data['enable'], 'updated_at' => time()]);
        return $this->fetch();
    }

    public function drop(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        if (!$this->rules()->where('id', $data['id'])->delete()) {
            abort(404, '规则已不存在，请刷新列表。');
        }
        return $this->fetch();
    }

    public function sort(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array', 'ids.*' => 'required|integer|min:1|distinct']);
        $ids = array_values(array_map('intval', $data['ids']));
        DB::transaction(function () use ($ids) {
            $current = $this->rules()->orderBy('id')->lockForUpdate()->pluck('id')->all();
            $sorted = $ids;
            sort($sorted, SORT_NUMERIC);
            if ($sorted !== array_map('intval', $current)) {
                abort(409, '规则列表已变更，请刷新后重新排序。');
            }
            $now = time();
            foreach ($ids as $position => $id) {
                $this->rules()->where('id', $id)->update(['sort' => $position + 1, 'updated_at' => $now]);
            }
        });
        return $this->fetch();
    }
}
