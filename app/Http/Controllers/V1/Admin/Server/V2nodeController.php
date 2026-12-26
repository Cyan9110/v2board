<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\NodeAccessService;
use App\Models\ServerV2node;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use ParagonIE_Sodium_Compat as SodiumCompat;
use App\Utils\Helper;

class V2nodeController extends Controller
{
    public function save(Request $request)
    {
        $params = $request->validate([
            'group_id' => 'required',
            'route_id' => 'nullable|array',
            'name' => 'required',
            'parent_id' => 'nullable|integer',
            'host' => 'required',
            'listen_ip' => 'nullable',
            'port' => 'required',
            'server_port' => 'required',
            'protocol' => 'required|in:shadowsocks,vmess,vless,trojan,tuic,hysteria2,anytls',
            'tls' => 'required|in:0,1,2',
            'tls_settings' => 'nullable|array',
            'flow' => 'nullable|in:xtls-rprx-vision',
            'network' => 'required|in:tcp,ws,grpc,http,httpupgrade,xhttp',
            'network_settings' => 'nullable|array',
            'trusted_x_forwarded_for' => 'nullable|array',
            'encryption' => 'nullable',
            'encryption_settings' => 'nullable|array',
            'disable_sni' => 'required|in:0,1',
            'udp_relay_mode' => 'nullable',
            'zero_rtt_handshake' => 'required|in:0,1',
            'congestion_control' => 'nullable',
            'cipher' => 'nullable',
            'up_mbps' => 'nullable|numeric',
            'down_mbps' => 'nullable|numeric',
            'obfs' => 'nullable',
            'obfs_password' => 'nullable',
            'padding_scheme' => 'nullable',
            'tags' => 'nullable|array',
            'rate' => 'required',
            'show' => 'nullable|in:0,1',
            'sort' => 'nullable'
        ]);
        $server = null;
        if ($request->input('id')) {
            $server = ServerV2node::find($request->input('id'));
            if (!$server) {
                abort(500, '服务器不存在');
            }
        }
        if ($params['protocol'] == 'anytls' && $params['tls'] === 0) {
            $params['tls'] = 1;
        }
        if (in_array($params['protocol'], ['hysteria2', 'trojan', 'tuic'])) {
            $params['tls'] = 1;
        }
        $parentId = array_key_exists('parent_id', $params) ? $params['parent_id'] : ($server->parent_id ?? null);
        if ($params['protocol'] === 'trojan' && $parentId) {
            $visited = $server ? [$server->id => true] : [];
            while ($parentId) {
                $parent = ServerV2node::find($parentId);
                if (!$parent || $parent->protocol !== 'trojan' || isset($visited[$parent->id])) {
                    abort(422, '请选择有效的 Trojan 父节点，不能循环关联');
                }
                $visited[$parent->id] = true;
                $parentId = $parent->parent_id;
            }
            $params['tls_settings'] = [];
        }
        $this->prepareReality($params);
        if (isset($params['tls_settings']) && !empty($params['tls_settings']['ech']) && $params['tls_settings']['ech'] === 'custom') {
            if (empty($params['tls_settings']['ech_server_name'])) {
                $params['tls_settings']['ech'] = '';
            } else {
                $outerSni = $params['tls_settings']['ech_server_name'];
                if (empty($params['tls_settings']['ech_key']) || empty($params['tls_settings']['ech_config'])) {
                    $echPair = Helper::generateEchKeyPair($outerSni);
                    if (empty($params['tls_settings']['ech_key'])) {
                        $params['tls_settings']['ech_key'] = $echPair['ech_key'];
                    }
                    if (empty($params['tls_settings']['ech_config'])) {
                        $params['tls_settings']['ech_config'] = $echPair['ech_config'];
                    }
                }
            }
        }
        if ((int)$params['tls'] === 1 && !empty($params['tls_settings']['cert_mode']) && $params['tls_settings']['cert_mode'] === 'remote') {
            if (empty($params['tls_settings']['tls_cert']) || empty($params['tls_settings']['tls_key'])) {
                $savedTlsSettings = $server ? $server->tls_settings : null;
                if (!empty($savedTlsSettings['tls_cert']) && !empty($savedTlsSettings['tls_key'])) {
                    $params['tls_settings']['tls_cert'] = $savedTlsSettings['tls_cert'];
                    $params['tls_settings']['tls_key'] = $savedTlsSettings['tls_key'];
                    if (!empty($savedTlsSettings['pinned_peer_cert_sha256'])) {
                        $params['tls_settings']['pinned_peer_cert_sha256'] = $savedTlsSettings['pinned_peer_cert_sha256'];
                    }
                }
            }
            if (empty($params['tls_settings']['tls_cert']) || empty($params['tls_settings']['tls_key'])) {
                $params['tls_settings'] = $this->generateCertificate($params['tls_settings']);
            }
        }
        if (isset($params['network_settings'])) {
            $ns = $params['network_settings'];
            if (isset($ns['acceptProxyProtocol'])) {
                $ns['acceptProxyProtocol'] = filter_var($ns['acceptProxyProtocol'], FILTER_VALIDATE_BOOLEAN);
            }
            $params['network_settings'] = $ns;
        }
        if ($params['network'] != 'tcp' && isset($params['encryption']) && $params['encryption'] != 'mlkem768x25519plus') {
            $params['flow'] = null;
        }
        if ($params['network'] == 'xhttp' && isset($params['network_settings'])) {
            $ns = $params['network_settings'];
            if (isset($ns['extra']) && is_array($ns['extra'])) {
                $extra = $ns['extra'];
                if (isset($extra['xPaddingObfsMode'])) {
                    $extra['xPaddingObfsMode'] = filter_var($extra['xPaddingObfsMode'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['noGRPCHeader'])) {
                    $extra['noGRPCHeader'] = filter_var($extra['noGRPCHeader'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['noSSEHeader'])) {
                    $extra['noSSEHeader'] = filter_var($extra['noSSEHeader'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['scMaxBufferedPosts'])) {
                    $extra['scMaxBufferedPosts'] = (int)$extra['scMaxBufferedPosts'];
                }
                if (isset($extra['xmux']) && is_array($extra['xmux'])) {
                    $xmux = $extra['xmux'];
                    if (isset($xmux['hKeepAlivePeriod'])) {
                        $xmux['hKeepAlivePeriod'] = (int)$xmux['hKeepAlivePeriod'];
                    }
                    $extra['xmux'] = $xmux;
                }
                if (isset($extra['downloadSettings']) && is_array($extra['downloadSettings'])) {
                    $downloadSettings = $extra['downloadSettings'];
                    if (isset($downloadSettings['port'])) {
                        $downloadSettings['port'] = (int)$downloadSettings['port'];
                    }
                    $extra['downloadSettings'] = $downloadSettings;
                }
                $ns['extra'] = $extra;
            }
            $params['network_settings'] = $ns;
        }
        $this->prepareEncryption($params);
        if (isset($params['padding_scheme'])) {
            $params['padding_scheme'] = json_decode($params['padding_scheme']);
        }

        if (!isset($params['up_mbps'])) {
            $params['up_mbps'] = 0;
        }
        if (!isset($params['down_mbps'])) {
            $params['down_mbps'] = 0;
        }

        if (isset($params['obfs'])) {
            if (!isset($params['obfs_password']))  $params['obfs_password'] = Helper::getServerKey($request->input('created_at'), 16);
        } else {
            $params['obfs_password'] = null;
        }

        if ($params['protocol'] == 'shadowsocks' && !isset($params['cipher'])) {
            $params['cipher'] = 'aes-128-gcm';
        }

        if ($server) {
            try {
                $server->update($params);
            } catch (\Exception $e) {
                abort(500, '保存失败');
            }
            return response([
                'data' => true
            ]);
        }

        if (!ServerV2node::create($params)) {
            abort(500, '创建失败');
        }
        return response([
            'data' => true
        ]);
    }

    private function prepareReality(array &$params): void
    {
        if (isset($params['tls']) && (int)$params['tls'] === 2) {
            $keyPair = SodiumCompat::crypto_box_keypair();
            $params['tls_settings'] = $params['tls_settings'] ?? [];
            if (!isset($params['tls_settings']['public_key'])) {
                $params['tls_settings']['public_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_publickey($keyPair));
            }
            if (!isset($params['tls_settings']['private_key'])) {
                $params['tls_settings']['private_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_secretkey($keyPair));
            }
            if (!isset($params['tls_settings']['short_id'])) {
                $params['tls_settings']['short_id'] = substr(sha1($params['tls_settings']['private_key']), 0, 8);
            }
            if (!isset($params['tls_settings']['server_port'])) {
                $params['tls_settings']['server_port'] = "443";
            }
        }
    }

    private function prepareEncryption(array &$params): void
    {
        if (isset($params['encryption']) && $params['encryption'] == 'mlkem768x25519plus') {
            $keyPair = SodiumCompat::crypto_box_keypair();
            $params['encryption_settings'] = $params['encryption_settings'] ?? [];
            if (!isset($params['encryption_settings']['mode'])) {
                $params['encryption_settings']['mode'] = 'native';
            }
            if (isset($params['encryption_settings']['rtt'])) {
                if ($params['encryption_settings']['rtt'] == '1rtt') {
                    $params['encryption_settings']['ticket'] = '0s';
                }
            } else {
                $params['encryption_settings']['rtt'] = '0rtt';
                $params['encryption_settings']['ticket'] = '600s';
            }
            if (!isset($params['encryption_settings']['private_key'])) {
                $params['encryption_settings']['private_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_secretkey($keyPair));
            }
            if (!isset($params['encryption_settings']['password'])) {
                $params['encryption_settings']['password'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_publickey($keyPair));
            }
        }
    }

    private function generateCertificate(array $settings): array
    {
        $sni = $settings['server_name'] ?? 'example.com';
        $key = openssl_pkey_new([
            "private_key_type" => OPENSSL_KEYTYPE_EC,
            "curve_name" => "prime256v1"
        ]);
        if ($key === false) {
            abort(500, '创建失败');
        }

        $csr = openssl_csr_new([
            'commonName' => $sni
        ], $key, [
            'digest_alg' => 'sha256'
        ]);

        if ($csr === false) {
            abort(500, '创建失败');
        }

        $cert = openssl_csr_sign(
            $csr,
            null,
            $key,
            3650,
            [
                'digest_alg' => 'sha256'
            ]
        );

        if ($cert === false) {
            abort(500, '创建失败');
        }

        if (!openssl_pkey_export($key, $tlsKey)) {
            abort(500, '创建失败');
        }

        if (!openssl_x509_export($cert, $tlsCert)) {
            abort(500, '创建失败');
        }

        $certDer = base64_decode(
            preg_replace(
                '/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/',
                '',
                $tlsCert
            ),
            true
        );

        if ($certDer === false) {
            abort(500, '创建失败');
        }

        $tlsPin = hash('sha256', $certDer);
        $settings['tls_cert'] = $tlsCert;
        $settings['tls_key'] = $tlsKey;
        $settings['pinned_peer_cert_sha256'] = $tlsPin;
        return $settings;
    }

    private function usedNames(bool $lock): array
    {
        $query = ServerV2node::orderBy('id');
        if ($lock) $query->lockForUpdate();
        $used = [];
        foreach ($query->get(['tls_settings']) as $node) {
            $settings = $node->tls_settings ?? [];
            foreach (array_merge((array)($settings['server_names'] ?? []), [$settings['server_name'] ?? '']) as $name) {
                $used[strtolower(rtrim($name, '.'))] = true;
            }
        }
        return $used;
    }

    private const PROTOCOLS = 'shadowsocks,vmess,vless,trojan,tuic,hysteria2,anytls';

    public function previewSni(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|distinct|min:1',
            'prefix' => 'nullable|string|max:62',
            'suffix' => 'required|string|max:252',
            'length' => 'required|integer|min:1|max:63',
            'alphabet' => 'required|in:letters,alphanumeric',
            'source_protocol' => 'sometimes|required|in:' . self::PROTOCOLS,
            'convert_vmess' => 'sometimes|boolean',
        ]);
        $prefix = strtolower($data['prefix'] ?? '');
        $suffix = '.' . strtolower(ltrim($data['suffix'], '.'));
        $sample = $prefix . str_repeat('a', $data['length']) . $suffix;
        if (!filter_var($sample, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || strlen($sample) > 253 || substr($suffix, -1) === '.') {
            abort(422, '请检查域名前后缀及随机长度，每段域名最多 63 个字符');
        }
        $protocol = $data['source_protocol'] ?? (!empty($data['convert_vmess']) ? 'vmess' : 'trojan');
        if (ServerV2node::whereIn('id', $data['ids'])->where('protocol', $protocol)
            ->where(function ($query) {
                $query->whereNull('parent_id')->orWhere('parent_id', 0);
            })->count() !== count($data['ids'])) {
            abort(422, '请选择对应协议的独立节点或父节点，子节点自动继承 TLS 配置');
        }
        $alphabet = 'abcdefghijklmnopqrstuvwxyz';
        if ($data['alphabet'] === 'alphanumeric') $alphabet .= '0123456789';
        $used = $this->usedNames(false);
        $names = [];
        foreach ($data['ids'] as $id) {
            for ($attempt = 0; $attempt < 256; $attempt++) {
                $name = $prefix;
                for ($i = 0; $i < $data['length']; $i++) {
                    $name .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }
                $name .= $suffix;
                if (!isset($used[$name])) {
                    $used[$name] = true;
                    $names[$id] = $name;
                    continue 2;
                }
            }
            abort(422, '无法生成足够的唯一 SNI，请增加随机长度');
        }
        return response(['data' => $names]);
    }

    private function protocolPatch(string $target, array $data, bool $convert): array
    {
        $fields = [
            'shadowsocks' => ['cipher'],
            'tuic' => ['disable_sni', 'zero_rtt_handshake', 'udp_relay_mode', 'congestion_control'],
            'hysteria2' => ['up_mbps', 'down_mbps', 'obfs', 'obfs_password'],
            'vless' => ['flow', 'encryption'],
            'anytls' => ['padding_json'],
            'vmess' => [], 'trojan' => []
        ];
        $allowed = array_merge($fields[$target], ['network', 'network_json', 'tls']);
        foreach (array_merge(...array_values($fields)) as $field) {
            if (isset($data[$field]) && !in_array($field, $allowed, true)) abort(422, "目标协议不支持 {$field}");
        }
        $patch = array_intersect_key($data, array_flip($allowed));
        $security = ['shadowsocks' => [0], 'vmess' => [0, 1], 'vless' => [0, 1, 2], 'anytls' => [1, 2]];
        if (isset($patch['tls']) && !in_array((int)$patch['tls'], $security[$target] ?? [1], true)) {
            abort(422, '目标协议不支持所选安全性');
        }
        if (in_array($target, ['tuic', 'hysteria2'], true) && (isset($patch['network_json']) || isset($patch['network']))) {
            abort(422, '该协议不支持传输配置');
        }
        if (isset($patch['network_json'])) {
            if (!is_object(json_decode($patch['network_json']))) abort(422, '传输配置必须是 JSON 对象');
            $patch['network_settings'] = json_decode($patch['network_json'], true);
            if (isset($patch['network_settings']['acceptProxyProtocol'])) {
                $flag = filter_var($patch['network_settings']['acceptProxyProtocol'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($flag === null) abort(422, 'acceptProxyProtocol 必须是布尔值');
                $patch['network_settings']['acceptProxyProtocol'] = $flag;
            }
            unset($patch['network_json']);
        }
        if (isset($patch['padding_json'])) {
            $padding = json_decode($patch['padding_json']);
            if (!is_array($padding) || count(array_filter($padding, 'is_string')) !== count($padding)) {
                abort(422, '填充方案必须是 JSON 字符串数组');
            }
            $patch['padding_scheme'] = $padding;
            unset($patch['padding_json']);
        }
        if ($convert) {
            $patch += [
                'cipher' => $target === 'shadowsocks' ? 'aes-128-gcm' : null,
                'flow' => null, 'encryption' => null, 'encryption_settings' => null,
                'disable_sni' => 0, 'zero_rtt_handshake' => 0,
                'udp_relay_mode' => $target === 'tuic' ? 'native' : null,
                'congestion_control' => $target === 'tuic' ? 'cubic' : null,
                'up_mbps' => 0, 'down_mbps' => 0, 'obfs' => null, 'obfs_password' => null,
                'padding_scheme' => null
            ];
        }
        return $patch;
    }

    private function applyProtocolPatch(ServerV2node $node, string $target, array $patch, bool $convert): void
    {
        // TLS is applied separately after comparing the old and new security modes.
        unset($patch['tls']);
        $networks = [
            'shadowsocks' => ['tcp', 'http'], 'trojan' => ['tcp', 'ws', 'grpc'],
            'tuic' => ['tcp'], 'hysteria2' => ['tcp']
        ];
        $allowed = $networks[$target] ?? ['tcp', 'ws', 'grpc', 'httpupgrade', 'xhttp'];
        $network = $patch['network'] ?? $node->network;
        if (!in_array($network, $allowed, true)) {
            if (isset($patch['network']) || isset($patch['network_settings'])) abort(422, "节点 #{$node->id} 的传输方式与目标协议不兼容");
            if ($convert) $network = 'tcp';
        }
        if ($network !== $node->network || ($convert && in_array($target, ['tuic', 'hysteria2'], true))) {
            $node->network_settings = [];
            $node->trusted_x_forwarded_for = null;
        }
        $node->network = $network;
        $node->protocol = $target;
        foreach ($patch as $key => $value) {
            $node->$key = in_array($key, ['flow', 'obfs', 'encryption'], true) && $value === 'none' ? null : $value;
        }
        if ($target === 'vless') {
            if ($network !== 'tcp' && $node->flow && $node->encryption !== 'mlkem768x25519plus') {
                if (isset($patch['flow'])) abort(422, 'Vision 流控需要 TCP 或 VLESS 加密');
                if (isset($patch['network']) || isset($patch['encryption'])) $node->flow = null;
            }
            if (array_key_exists('encryption', $patch)) {
                $params = ['encryption' => $node->encryption, 'encryption_settings' => $node->encryption_settings];
                $this->prepareEncryption($params);
                $node->encryption_settings = $node->encryption ? $params['encryption_settings'] : null;
            }
        }
        if ($target === 'hysteria2' && (array_key_exists('obfs', $patch) || isset($patch['obfs_password']))) {
            if (!$node->obfs && isset($patch['obfs_password'])) abort(422, '请先启用 Salamander 混淆');
            $node->obfs_password = $node->obfs ? ($node->obfs_password ?: bin2hex(random_bytes(16))) : null;
        }
    }

    public function batchTls(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|distinct|min:1',
            'cert_mode' => 'sometimes|required|in:self,remote,http,dns,none',
            'server_name' => 'sometimes|required|string|max:253|regex:/^[a-zA-Z0-9._-]+$/',
            'names' => 'sometimes|required|array',
            'names.*' => 'required|string|max:253|distinct',
            'allow_insecure' => 'sometimes|required|in:0,1',
            'reject_unknown_sni' => 'sometimes|required|in:0,1',
            'fingerprint' => 'sometimes|required|string|in:chrome,firefox,safari,ios,android,edge,360,qq',
            'ech' => 'sometimes|required|in:none,cloudflare,custom',
            'ech_server_name' => 'required_if:ech,custom|nullable|string|max:253',
            'ech_key' => 'required_with:ech_config|nullable|string|max:16384',
            'ech_config' => 'required_with:ech_key|nullable|string|max:16384',
            'regenerate' => 'sometimes|boolean',
            'source_protocol' => 'sometimes|required|in:' . self::PROTOCOLS,
            'convert_vmess' => 'sometimes|boolean',
            'target_protocol' => 'sometimes|required|in:' . self::PROTOCOLS,
            'tls' => 'sometimes|required|in:0,1,2',
            'network' => 'sometimes|required|in:tcp,ws,grpc,http,httpupgrade,xhttp',
            'network_json' => 'sometimes|required|string|json|max:60000',
            'padding_json' => 'sometimes|required|string|json|max:60000',
            'cipher' => 'sometimes|required|in:aes-128-gcm,aes-192-gcm,aes-256-gcm,chacha20-ietf-poly1305,2022-blake3-aes-128-gcm,2022-blake3-aes-256-gcm',
            'flow' => 'sometimes|required|in:none,xtls-rprx-vision',
            'encryption' => 'sometimes|required|in:none,mlkem768x25519plus',
            'up_mbps' => 'sometimes|required|integer|min:0|max:2147483647',
            'down_mbps' => 'sometimes|required|integer|min:0|max:2147483647',
            'obfs' => 'sometimes|required|in:none,salamander',
            'obfs_password' => 'sometimes|required|string|max:255',
            'disable_sni' => 'sometimes|required|in:0,1',
            'zero_rtt_handshake' => 'sometimes|required|in:0,1',
            'udp_relay_mode' => 'sometimes|required|in:native,quic',
            'congestion_control' => 'sometimes|required|in:cubic,new_reno,bbr',
            'target_parent_id' => 'sometimes|integer|min:1',
        ]);
        $changes = array_intersect_key($data, array_flip(['cert_mode', 'server_name', 'allow_insecure', 'reject_unknown_sni', 'fingerprint']));
        if (isset($data['ech'])) {
            $changes['ech'] = $data['ech'] === 'none' ? '' : $data['ech'];
            if ($data['ech'] === 'custom') {
                $outer = strtolower(trim($data['ech_server_name']));
                if (!filter_var($outer, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || substr($outer, -1) === '.') {
                    abort(422, '请填写有效的 ECH 外层域名');
                }
                $changes['ech_server_name'] = $outer;
                if (!empty($data['ech_key']) || !empty($data['ech_config'])) {
                    foreach (['ech_key', 'ech_config'] as $field) {
                        if (base64_decode($data[$field], true) === false) abort(422, 'ECH Key 和 Config 需使用 Base64 格式');
                        $changes[$field] = $data[$field];
                    }
                }
            }
        }
        $regenerate = !empty($data['regenerate']);
        $source = $data['source_protocol'] ?? (!empty($data['convert_vmess']) ? 'vmess' : 'trojan');
        $target = $data['target_protocol'] ?? 'trojan';
        $convert = $source !== $target;
        $patch = $this->protocolPatch($target, $data, $convert);
        if (($target === 'shadowsocks' || (isset($data['tls']) && (int)$data['tls'] === 0))
            && ($changes || $regenerate || isset($data['names']))) abort(422, '当前安全性不支持 TLS 配置');
        if (!$convert && !$changes && !$patch && !$regenerate && empty($data['names'])) abort(422, '请选择要修改的设置');
        if ($convert && $target !== 'shadowsocks' && !isset($data['tls'])) $data['tls'] = 1;
        if ($convert && (int)($data['tls'] ?? 0) === 1) $changes['cert_mode'] = $changes['cert_mode'] ?? 'remote';

        DB::transaction(function () use ($data, $changes, $regenerate, $convert, $source, $target, $patch) {
            $query = ServerV2node::orderBy('id');
            if (!$convert && !isset($data['names'])) $query->whereIn('id', $data['ids']);
            $all = $query->lockForUpdate()->get()->keyBy('id');
            $nodes = $all->only($data['ids'])->keyBy('id');
            if ($nodes->where('protocol', $source)->count() !== count($data['ids'])) {
                abort(409, '所选节点的协议或数量已变化，请刷新后重试');
            }
            if ($convert) {
                foreach ($all as $child) {
                    if ($child->parent_id && $nodes->has($child->parent_id) && !$nodes->has($child->id)
                        && $child->protocol !== $target) {
                        abort(422, "请同时选择父节点 #{$child->parent_id} 下的子节点 #{$child->id}，避免协议不一致");
                    }
                }
                foreach ($nodes as $node) {
                    if (!$node->parent_id) continue;
                    $node->parent_id = $data['target_parent_id'] ?? $node->parent_id;
                    $parent = $all->get($node->parent_id);
                    if (!$parent || $parent->parent_id || ($parent->protocol !== $target && !$nodes->has($parent->id))) {
                        abort(422, "子节点 #{$node->id} 需要同时勾选原父节点，或指定已有的目标协议父节点");
                    }
                }
            }
            $ids = $nodes->reject(function ($node) {
                return $node->parent_id;
            })->keys()->all();
            if (isset($data['names'])) {
                if (isset($changes['server_name']) || count($data['names']) !== count($ids)) {
                    abort(422, '请重新预览 SNI');
                }
                $used = $this->usedNames(true);
                foreach ($ids as $id) {
                    $name = $data['names'][$id] ?? '';
                    if (!filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || substr($name, -1) === '.') {
                        abort(422, '请重新预览 SNI');
                    }
                    if (isset($used[strtolower($name)])) abort(409, 'SNI 已被占用，请重新生成');
                    $used[strtolower($name)] = true;
                }
            }
            // Apply root settings first so converted children can use the final parent configuration.
            foreach ($nodes->sortBy(function ($node) { return (int)(bool)$node->parent_id; }) as $node) {
                $this->applyProtocolPatch($node, $target, $patch, $convert);
                if ($node->parent_id) {
                    if ($convert) {
                        $parent = $all->get($node->parent_id);
                        $node->tls = $parent->tls;
                        $node->tls_settings = $target === 'trojan' ? [] : array_diff_key($parent->tls_settings ?? [],
                            array_flip(['private_key', 'ech_key', 'tls_cert', 'tls_key', 'cert_file', 'key_file', 'provider', 'dns_env']));
                        if ($target === 'vless') {
                            $node->encryption = $parent->encryption;
                            $node->encryption_settings = array_diff_key($parent->encryption_settings ?? [], ['private_key' => true]);
                        }
                        if ($target === 'shadowsocks') $node->cipher = $parent->cipher;
                        if ($target === 'hysteria2') {
                            $node->obfs = $parent->obfs;
                            $node->obfs_password = $parent->obfs_password;
                        }
                    } elseif (!$patch && !$ids) {
                        abort(422, '子节点请编辑协议配置，安全设置请修改父节点');
                    }
                    if ($node->isDirty() && !$node->save()) abort(500, '子节点保存失败');
                    continue;
                }
                if (($convert && $target === 'shadowsocks') || (isset($data['tls']) && (int)$data['tls'] === 0)) {
                    $node->tls = 0;
                    $node->tls_settings = [];
                    if (!$node->save()) abort(500, '批量保存失败');
                    continue;
                }
                if (($target === 'shadowsocks' || (isset($data['tls']) && (int)$data['tls'] === 0))
            && ($changes || $regenerate || isset($data['names']))) abort(422, '当前安全性不支持 TLS 配置');
        if (!$convert && !$changes && !$regenerate && !isset($data['names']) && !isset($data['tls'])) {
                    if ($node->isDirty() && !$node->save()) abort(500, '批量保存失败');
                    continue;
                }
                $tls = (int)($data['tls'] ?? (isset($changes['cert_mode']) ? 1 : $node->tls));
                if (!$tls) abort(422, "节点 #{$node->id} 未开启 TLS，请选择安全性");
                $old = (int)$node->tls === $tls ? ($node->tls_settings ?? []) : [];
                $node->tls = $tls;
                if (isset($data['names'])) $changes['server_name'] = $data['names'][$node->id];
                $settings = array_replace($old, $changes);
                if (isset($changes['ech'])) {
                    if ($changes['ech'] !== 'custom') {
                        unset($settings['ech_server_name'], $settings['ech_key'], $settings['ech_config']);
                    } elseif (!isset($changes['ech_key'])) {
                        $settings = array_replace($settings, Helper::generateEchKeyPair($changes['ech_server_name']));
                    }
                }
                if ($tls === 2) {
                    if (isset($changes['ech']) || $regenerate || isset($changes['cert_mode'])) abort(422, 'REALITY 不支持证书或 ECH 配置');
                    if (empty($settings['server_name'])) abort(422, "节点 #{$node->id} 的 REALITY 需要 Server Name");
                    $params = ['tls' => 2, 'tls_settings' => $settings];
                    $this->prepareReality($params);
                    $node->tls_settings = $params['tls_settings'];
                    if (!$node->save()) abort(500, 'REALITY 保存失败');
                    continue;
                }
                $mode = $settings['cert_mode'] ?? 'self';
                $switching = $convert || (isset($changes['cert_mode']) && ($old['cert_mode'] ?? 'self') !== $mode);
                $newName = isset($changes['server_name']) && ($old['server_name'] ?? '') !== $settings['server_name'];
                if ($regenerate && $mode !== 'remote') abort(422, '重新生成仅适用于面板下发证书');
                if ($mode === 'dns' && $switching && (empty($settings['provider']) || empty($settings['dns_env']))) {
                    abort(422, "节点 #{$node->id} 缺少 DNS 服务商或凭据");
                }
                if ($newName && isset($settings['server_names'])) {
                    $settings['server_names'] = [$settings['server_name']];
                }
                if ($mode === 'remote' && ($regenerate || $newName || isset($changes['cert_mode']))) {
                    if ($convert || $regenerate || $newName || empty($settings['tls_cert']) || empty($settings['tls_key'])
                        || !openssl_x509_check_private_key($settings['tls_cert'], $settings['tls_key'])) {
                        $settings = $this->generateCertificate($settings);
                        $switching = true;
                    }
                    $settings['pinned_peer_cert_sha256'] = openssl_x509_fingerprint($settings['tls_cert'], 'sha256');
                    if ($switching) {
                        $prefix = '/etc/v2node/' . $target . $node->id . '-remote-' . substr($settings['pinned_peer_cert_sha256'], 0, 16);
                        $settings['cert_file'] = $prefix . '.cer';
                        $settings['key_file'] = $prefix . '.key';
                    }
                } elseif ($switching) {
                    unset($settings['tls_cert'], $settings['tls_key'], $settings['pinned_peer_cert_sha256']);
                    $prefix = '/etc/v2node/' . $target . $node->id . '-' . $mode;
                    $settings['cert_file'] = $prefix . '.cer';
                    $settings['key_file'] = $prefix . '.key';
                }
                $node->tls_settings = $settings;
                if ($node->isDirty() && !$node->save()) abort(500, '批量保存失败');
            }
        });
        return response(['data' => true]);
    }

    public function drop(Request $request)
    {
        if ($request->input('id')) {
            $server = ServerV2node::find($request->input('id'));
            if (!$server) {
                abort(500, '节点ID不存在');
            }
        }
        return response([
            'data' => (new NodeAccessService())->deleteNode('v2node', $server)
        ]);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'show' => 'nullable|in:0,1',
        ]);

        $server = ServerV2node::find($request->input('id'));

        if (!$server) {
            abort(500, '该服务器不存在');
        }
        try {
            $server->update($params);
        } catch (\Exception $e) {
            abort(500, '保存失败');
        }
        return response([
            'data' => true
        ]);
    }

    public function copy(Request $request)
    {
        $server = ServerV2node::find($request->input('id'));
        if (!$server) {
            abort(500, '服务器不存在');
        }
        $server->show = 0;
        if ($server->protocol === 'trojan' && $server->parent_id) {
            $server->tls_settings = [];
        }
        if (!ServerV2node::create($server->toArray())) {
            abort(500, '复制失败');
        }

        return response([
            'data' => true
        ]);
    }
}
