<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\NodeAccessService;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ManageController extends Controller
{
    public function getNodes(Request $request)
    {
        $serverService = new ServerService();
        return response([
            'data' => $serverService->getAllServers()
        ]);
    }

    public function access(Request $request, NodeAccessService $access)
    {
        [$type, $node] = $this->accessNode($request);
        return response()->json(['data' => $access->settings($type, $node)])->header('Cache-Control', 'private, no-store');
    }

    public function previewAccess(Request $request, NodeAccessService $access)
    {
        $this->accessNode($request);
        $data = $request->validate([
            'entries' => 'present|array|max:500',
            'entries.*' => 'required|string|max:255',
        ]);
        return response()->json(['data' => $access->resolveUsers($data['entries'])])->header('Cache-Control', 'private, no-store');
    }

    public function saveAccess(Request $request, NodeAccessService $access)
    {
        [$type, $node] = $this->accessNode($request);
        $data = $request->validate([
            'mode' => 'required|in:groups,selected',
            'user_ids' => 'present|array|max:500',
            'user_ids.*' => 'integer|min:1|distinct',
        ]);
        if ($data['mode'] === 'selected') {
            $resolved = $access->resolveUsers(array_map('strval', $data['user_ids']));
            if ($resolved['unmatched']) {
                abort(422, '部分用户已不存在，请重新预览名单。');
            }
        }
        $access->save($type, $node, $data['mode'], $data['user_ids']);
        return response()->json(['data' => true]);
    }

    private function accessNode(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(NodeAccessService::TYPES)],
            'id' => 'required|integer|min:1',
        ]);
        $node = (new ServerService())->getServer($data['id'], $data['type']);
        if (!$node) {
            abort(404, '节点不存在。');
        }
        return [$data['type'], $node];
    }

    public function sort(Request $request)
    {
        ini_set('post_max_size', '5m');
        $params = $request->only(
            'shadowsocks',
            'vmess',
            'vless',
            'trojan',
            'tuic',
            'hysteria',
            'anytls',
            'v2node'
        ) ?? [];
        if (empty($params)) {
            $params = [
                'shadowsocks' => $_POST['shadowsocks'] ?? null,
                'vmess'       => $_POST['vmess'] ?? null,
                'vless'       => $_POST['vless'] ?? null,
                'trojan'      => $_POST['trojan'] ?? null,
                'tuic'        => $_POST['tuic'] ?? null,
                'hysteria'    => $_POST['hysteria'] ?? null,
                'anytls'      => $_POST['anytls'] ?? null,
                'v2node'      => $_POST['v2node'] ?? null,
            ];
        }
        DB::beginTransaction();
        foreach ($params as $k => $v) {
            $model = 'App\\Models\\Server' . ucfirst($k);
            foreach($v as $id => $sort) {
                if (!$model::find($id)->update(['sort' => $sort])) {
                    DB::rollBack();
                    abort(500, '保存失败');
                }
            }
        }
        DB::commit();
        return response([
            'data' => true
        ]);
    }
}
