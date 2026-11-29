<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class NodeAccessService
{
    public const TYPES = ['shadowsocks', 'vmess', 'trojan', 'hysteria', 'tuic', 'vless', 'anytls', 'v2node'];
    private const POLICIES = 'v2_server_access_policy';
    private const USERS = 'v2_server_access_user';

    public function filterServers(array $servers, int $userId): array
    {
        if (!$servers) {
            return [];
        }
        $ids = array_map(static function ($server) {
            return ($server['parent_id'] ?? null) ?: $server['id'];
        }, $servers);
        $policies = DB::table(self::POLICIES . ' as policy')
            ->leftJoin(self::USERS . ' as grant', function (JoinClause $join) use ($userId) {
                $join->on('policy.id', '=', 'grant.policy_id')->where('grant.user_id', $userId);
            })
            ->whereIn('policy.node_id', array_unique($ids))
            ->whereIn('policy.node_type', array_unique(array_column($servers, 'type')))
            ->get(['policy.node_type', 'policy.node_id', 'grant.user_id']);

        $denied = [];
        foreach ($policies as $policy) {
            if ($policy->user_id === null) {
                $denied[$policy->node_type][$policy->node_id] = true;
            }
        }
        return array_values(array_filter($servers, static function ($server) use ($denied) {
            $id = ($server['parent_id'] ?? null) ?: $server['id'];
            return !isset($denied[$server['type']][$id]);
        }));
    }

    public function filterUserQuery($query, string $type, Model $node): void
    {
        $target = ['node_type' => $type, 'node_id' => $node->parent_id ?: $node->id];
        $policy = DB::table(self::POLICIES)->select('id')->where($target);
        $grants = DB::table(self::USERS)->select('user_id')->whereIn('policy_id', $policy);
        $query->where(function ($query) use ($target, $grants) {
            $query->whereNotExists(function ($lookup) use ($target) {
                $lookup->select('id')->from(self::POLICIES)->where($target);
            })->orWhereIn('id', $grants);
        });
    }

    public function settings(string $type, Model $node): array
    {
        $id = (int)($node->parent_id ?: $node->id);
        $policy = $this->policy($type, $id);

        return [
            'mode' => $policy === null ? 'groups' : 'selected',
            'inherited_from' => $node->parent_id ? $id : null,
            'users' => $policy === null ? [] : DB::table(self::USERS . ' as grant')
                ->leftJoin('v2_user as user', 'user.id', '=', 'grant.user_id')
                ->where('grant.policy_id', $policy)->orderBy('grant.user_id')
                ->get(['grant.user_id as id', 'user.email']),
        ];
    }

    public function resolveUsers(array $entries): array
    {
        $ids = [];
        $emails = [];
        foreach ($entries as $entry) {
            if (ctype_digit($entry)) {
                $id = filter_var(ltrim($entry, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $ids[] = $id;
                }
            } else {
                $emails[] = $entry;
            }
        }
        $byId = $ids ? User::whereIntegerInRaw('id', $ids)->get(['id', 'email'])->keyBy('id') : [];
        $byEmail = $emails ? User::whereIn('email', $emails)->get(['id', 'email'])
            ->keyBy(static function ($user) {
                return strtolower($user->email);
            }) : [];
        $users = [];
        $unmatched = [];
        foreach ($entries as $entry) {
            $user = ctype_digit($entry)
                ? ($byId[ltrim($entry, '0')] ?? null)
                : ($byEmail[strtolower($entry)] ?? null);
            if (!$user) {
                $unmatched[] = $entry;
                continue;
            }
            $users[$user->id] = ['id' => $user->id, 'email' => $user->email];
        }
        return ['users' => array_values($users), 'unmatched' => $unmatched];
    }

    public function save(string $type, Model $node, string $mode, array $userIds): void
    {
        DB::transaction(function () use ($type, $node, $mode, $userIds) {
            $node = $node->newQuery()->whereKey($node->id)->lockForUpdate()->firstOrFail();
            if ($node->parent_id) {
                abort(422, '别名节点继承源节点的下发范围，请编辑源节点。');
            }
            $target = ['node_type' => $type, 'node_id' => $node->id];
            $query = DB::table(self::POLICIES)->where($target);
            if ($mode === 'groups') {
                $query->delete();
                return;
            }

            $policy = $query->value('id') ?? DB::table(self::POLICIES)->insertGetId($target);
            DB::table(self::USERS)->where('policy_id', $policy)->delete();
            foreach (array_chunk($userIds, 500) as $batch) {
                DB::table(self::USERS)->insert(array_map(static function ($userId) use ($policy) {
                    return ['policy_id' => $policy, 'user_id' => $userId];
                }, $batch));
            }
        }, 3);
    }

    public function deleteNode(string $type, Model $node): bool
    {
        return DB::transaction(function () use ($type, $node) {
            $node = $node->newQuery()->whereKey($node->id)->lockForUpdate()->first();
            if (!$node) {
                return false;
            }
            $policy = DB::table(self::POLICIES)->where(['node_type' => $type, 'node_id' => $node->id]);
            if ($policy->exists() && $node->newQuery()->where('parent_id', $node->id)->exists()) {
                abort(422, '请先处理继承此节点权限的别名节点。');
            }
            if (!$node->delete()) {
                return false;
            }
            $policy->delete();
            return true;
        }, 3);
    }

    private function policy(string $type, int $id): ?int
    {
        $policy = DB::table(self::POLICIES)->where(['node_type' => $type, 'node_id' => $id])->value('id');
        return $policy === null ? null : (int)$policy;
    }
}
