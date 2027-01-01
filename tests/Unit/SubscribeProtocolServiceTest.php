<?php

namespace Tests\Unit;

use App\Services\SubscribeProtocolService;
use Tests\TestCase;

class SubscribeProtocolServiceTest extends TestCase
{
    public function testDefaultProtocolFiltering()
    {
        $service = new SubscribeProtocolService();
        $nodes = [
            ['type' => 'vmess'],
            ['type' => 'v2node', 'protocol' => 'anytls', 'id' => 1],
            ['type' => 'trojan', 'id' => 1],
            ['type' => 'v2node', 'protocol' => 'trojan'],
            ['type' => 'anytls'],
            ['type' => 'v2node'],
            ['type' => 'hysteria', 'version' => '2'],
            ['type' => 'hysteria', 'version' => 1],
            ['type' => 'v2node', 'protocol' => 'hysteria2'],
        ];

        config(['v2board.subscribe_protocol_enabled' => 0]);
        $this->assertSame($nodes, $service->filter($nodes));
        config(['v2board.subscribe_protocol_enabled' => 1]);
        foreach ([
            [['trojan'], [2, 3]],
            [['anytls'], [1, 4]],
            [['trojan', 'anytls'], [1, 2, 3, 4]],
            [['hysteria'], [7]],
            [['hysteria2'], [6, 8]],
            [['tuic'], []],
            [[], []],
        ] as [$protocols, $indexes]) {
            config(['v2board.subscribe_default_protocols' => $protocols]);
            $expected = array_map(function ($index) use ($nodes) {
                return $nodes[$index];
            }, $indexes);
            $this->assertSame($expected, $service->filter($nodes));
        }
    }

    public function testUserAgentSelectionAndFallback()
    {
        $service = new class extends SubscribeProtocolService {
            protected function enabledRules(): iterable
            {
                foreach ([
                    ['^invalid[', ['vmess'], true],
                    ['^broken', ['unknown'], false],
                    ["^other\r\n\n^hiddify", ['anytls'], true],
                    ['^dual', ['anytls', 'vmess'], true],
                    ['^strict', ['tuic'], false],
                    ['^missing', ['tuic'], true],
                    ['sing-box|^missing|^strict', ['vmess'], true],
                ] as [$ua, $protocols, $fallback]) {
                    yield (object)['ua_regex' => $ua, 'protocols' => json_encode($protocols), 'fallback' => $fallback];
                }
            }
        };
        $trojan = ['type' => 'trojan'];
        $anytls = ['type' => 'v2node', 'protocol' => 'anytls'];
        $vmess = ['type' => 'vmess'];
        $nodes = [$vmess, $trojan, $anytls];
        $ua = 'HiddifyNext/2.7.0 (ios) like ClashMeta v2ray sing-box';
        config(['v2board.subscribe_protocol_enabled' => 0, 'v2board.subscribe_default_protocols' => ['trojan']]);
        $this->assertSame($nodes, $service->filter($nodes, $ua));
        config(['v2board.subscribe_protocol_enabled' => 1]);
        $this->assertSame([$anytls], $service->filter($nodes, $ua));
        $this->assertSame([$trojan], $service->filter([$vmess, $trojan], $ua));
        $this->assertSame([$vmess, $anytls], $service->filter($nodes, 'DUAL'));
        $this->assertSame([$anytls], $service->filter([$trojan, $anytls], 'dual'));
        $this->assertSame([], $service->filter($nodes, 'strict'));
        $this->assertSame([$trojan], $service->filter($nodes, 'missing'));
        $this->assertSame([], $service->filter([$vmess], 'missing'));
        foreach (['unknown', 'broken', '', null] as $agent) {
            $this->assertSame([$trojan], $service->filter($nodes, $agent));
        }
    }

    public function testProtocolNameModesAndReservedNames()
    {
        $service = new SubscribeProtocolService();
        $nodes = [
            ['name' => '香港', 'type' => 'trojan'],
            ['name' => '香港', 'type' => 'v2node', 'protocol' => 'anytls'],
            ['name' => '美国', 'type' => 'anytls'],
        ];
        config(['v2board.subscribe_protocol_enabled' => 1, 'v2board.subscribe_default_protocols' => ['trojan', 'anytls']]);
        foreach ([
            'none' => ['香港', '香港 (2)', '美国'],
            'duplicate' => ['香港 [Trojan]', '香港 [AnyTLS]', '美国'],
            'multiple' => ['香港 [Trojan]', '香港 [AnyTLS]', '美国 [AnyTLS]'],
            'always' => ['香港 [Trojan]', '香港 [AnyTLS]', '美国 [AnyTLS]'],
        ] as $mode => $expected) {
            config(['v2board.subscribe_protocol_name_mode' => $mode]);
            $this->assertSame($expected, array_column($service->filter($nodes), 'name'));
        }
        $this->assertSame(['香港 [Trojan]'], array_column($service->filter([$nodes[0]]), 'name'));
        $this->assertSame('香港', $nodes[0]['name']);
        $reserved = [
            $nodes[0], $nodes[0],
            ['name' => '香港 [Trojan]', 'type' => 'trojan'],
            ['name' => '香港 [Trojan] (2)', 'type' => 'trojan'],
        ];
        config(['v2board.subscribe_protocol_name_mode' => 'duplicate']);
        $this->assertSame(['香港 [Trojan] (3)', '香港 [Trojan] (4)', '香港 [Trojan]', '香港 [Trojan] (2)'],
            array_column($service->filter($reserved), 'name'));
        config(['v2board.subscribe_protocol_name_mode' => 'always']);
        $this->assertSame([$reserved[2]], $service->filter([$reserved[2]]));
        config(['v2board.subscribe_protocol_enabled' => 0]);
        $this->assertSame($nodes, $service->filter($nodes));
    }

    public function testNamesAreAssignedAfterFilteringAndFallback()
    {
        $service = new class extends SubscribeProtocolService {
            protected function enabledRules(): iterable
            {
                yield (object)['ua_regex' => '^client', 'protocols' => '["anytls"]', 'fallback' => true];
            }
        };
        $nodes = [['name' => '线路', 'type' => 'trojan'], ['name' => '线路', 'type' => 'anytls']];
        config(['v2board.subscribe_protocol_enabled' => 1, 'v2board.subscribe_default_protocols' => ['trojan']]);
        foreach (['multiple', 'duplicate'] as $mode) {
            config(['v2board.subscribe_protocol_name_mode' => $mode]);
            $this->assertSame([$nodes[1]], $service->filter($nodes, 'client'));
            $this->assertSame([$nodes[0]], $service->filter($nodes, 'client', \App\Protocols\Singbox\SingboxOld::class));
        }
        config(['v2board.subscribe_protocol_name_mode' => 'always']);
        $this->assertSame('线路 [AnyTLS]', $service->filter($nodes, 'client')[0]['name']);
        $this->assertSame('线路 [Trojan]', $service->filter($nodes, 'client', \App\Protocols\Clash::class)[0]['name']);
    }

    public function testPreviewMatchesDeliveryAndDoesNotExposeConnectionData()
    {
        $service = new class extends SubscribeProtocolService {
            protected function enabledRules(): iterable
            {
                yield (object)[
                    'id' => 8, 'name' => '客户端', 'sort' => 2,
                    'ua_regex' => "^other\n^client", 'protocols' => '["anytls"]', 'fallback' => 1,
                ];
            }
        };
        $nodes = [
            ['id' => 1, 'name' => '香港', 'type' => 'trojan', 'host' => 'private.example'],
            ['id' => 1, 'name' => '香港', 'type' => 'v2node', 'protocol' => 'anytls',
                'tls_settings' => ['private_key' => 'secret']],
        ];
        config(['v2board.subscribe_protocol_enabled' => 0, 'v2board.subscribe_default_protocols' => ['trojan'],
            'v2board.subscribe_protocol_name_mode' => 'always']);
        $test = $service->preview('Client', 'meta', null);
        $this->assertSame(false, $test['enabled']);
        $this->assertSame('^client', $test['rule']['expression']);
        $this->assertSame(8, $test['rule']['id']);
        $this->assertSame(null, $test['nodes']);
        $this->assertSame(null, $test['fallback']);
        $this->assertSame($nodes, $service->filter($nodes, 'Client'));
        config(['v2board.subscribe_protocol_enabled' => 1]);
        $test = $service->preview('Client', 'meta', $nodes);
        $this->assertSame('ClashMeta', $test['format']);
        $this->assertSame(['trojan' => 1, 'anytls' => 1], $test['available']);
        $this->assertSame([['id' => 1, 'type' => 'v2node', 'protocol' => 'anytls', 'name' => '香港 [AnyTLS]']], $test['nodes']);
        $this->assertSame(false, $test['fallback']);
        $test = $service->preview('Client', 'sing-box/1.9.0', $nodes);
        $this->assertSame(true, $test['fallback']);
        $this->assertSame(['trojan' => 1], $test['delivered']);
        $this->assertSame(['trojan'], $test['effective']);
        $selected = $service->filter($nodes, 'Client', \App\Protocols\Singbox\SingboxOld::class);
        $this->assertSame(array_column($selected, 'name'), array_column($test['nodes'], 'name'));
        $this->assertSame('App YAML', $service->preview('Client', null, $nodes, true)['format']);
        $this->assertSame([], $service->preview('Client', null, [])['nodes']);
        $this->assertSame(null, $service->preview('', null, $nodes)['rule']);
    }

    public function testSuccessfulDeliveryCapturesOnlyRuleAndFinalProtocols()
    {
        $service = new class extends SubscribeProtocolService {
            public $queries = 0;
            protected function enabledRules(): iterable
            {
                $this->queries++;
                yield (object)[
                    'id' => 17, 'name' => '优先 AnyTLS', 'sort' => 1,
                    'ua_regex' => '^test', 'protocols' => '["anytls"]', 'fallback' => 1,
                ];
            }
        };
        $nodes = [
            ['name' => 'A', 'type' => 'v2node', 'protocol' => 'anytls', 'host' => 'secret'],
            ['name' => 'B', 'type' => 'trojan'],
            ['name' => 'C', 'type' => 'anytls'],
        ];
        config(['v2board.subscribe_protocol_enabled' => 1, 'v2board.subscribe_default_protocols' => ['trojan', 'anytls']]);
        config(['v2board.subscribe_protocol_name_mode' => 'duplicate']);
        [$selected, $snapshot] = $service->delivery($nodes, 'test', \App\Protocols\ClashMeta::class);
        $this->assertSame(1, $service->queries);
        $this->assertSame([$nodes[0], $nodes[2]], $selected);
        $this->assertSame([
            'enabled' => true, 'rule_id' => 17, 'rule_name' => '优先 AnyTLS',
            'fallback' => false, 'protocols' => ['AnyTLS'],
        ], $snapshot);
        [$selected, $fallback] = $service->delivery($nodes, 'test', \App\Protocols\Clash::class);
        $this->assertSame([$nodes[1]], $selected);
        $this->assertSame(true, $fallback['fallback']);
        $this->assertSame(17, $fallback['rule_id']);
        $this->assertSame(['Trojan'], $fallback['protocols']);
        [, $defaults] = $service->delivery($nodes, 'unknown', \App\Protocols\General::class);
        $this->assertSame(null, $defaults['rule_id']);
        $this->assertSame(['Trojan', 'AnyTLS'], $defaults['protocols']);
        $this->assertSame($defaults, $service->delivery(array_reverse($nodes), 'unknown', \App\Protocols\General::class)[1]);
        config(['v2board.subscribe_protocol_enabled' => 0]);
        [$selected, $legacy] = $service->delivery($nodes, 'test', \App\Protocols\Singbox\SingboxOld::class);
        $this->assertSame($nodes, $selected);
        $this->assertSame(false, $legacy['enabled']);
        $this->assertSame(['Trojan'], $legacy['protocols']);
        $this->assertSame([], $service->delivery([], 'test', \App\Protocols\General::class)[1]['protocols']);
    }

    public function testEntryMappingIsScopedAndSharedWithPreview()
    {
        $service = new class extends SubscribeProtocolService {
            protected function enabledRules(): iterable
            {
                yield (object)[
                    'ua_regex' => '^client', 'protocols' => '["anytls"]', 'fallback' => 1,
                    'entries' => json_encode([
                        ['node' => 'v2node:15', 'port' => 8443],
                        ['source_host' => '*.old.example', 'host' => '*.new.example', 'source_port' => 443],
                        ['protocol' => 'anytls', 'host' => '2001:db8::1', 'port' => 9443],
                    ]),
                ];
            }
        };
        config(['v2board.subscribe_protocol_enabled' => 1, 'v2board.subscribe_default_protocols' => ['trojan'],
            'v2board.subscribe_protocol_name_mode' => 'duplicate']);
        $tls = ['server_name' => 'sni.example', 'pinned_peer_cert_sha256' => str_repeat('a', 64)];
        $nodes = [
            ['id' => 15, 'type' => 'v2node', 'protocol' => 'anytls', 'name' => 'A', 'host' => 'a.old.example',
                'tls_settings' => $tls, 'port' => '1000-2000', 'mport' => '1000-2000'],
            ['id' => 15, 'type' => 'anytls', 'name' => 'B', 'host' => 'b.hk.OLD.example', 'port' => 443],
            ['id' => 16, 'type' => 'anytls', 'name' => 'C', 'host' => 'notold.example', 'port' => 443],
            ['id' => 17, 'type' => 'trojan', 'name' => 'D', 'host' => 'd.old.example', 'port' => 443],
        ];
        $format = \App\Protocols\ClashMeta::class;
        [$result, $snapshot] = $service->delivery($nodes, 'CLIENT', $format);
        $this->assertSame(['a.old.example', 'b.hk.new.example', '2001:db8::1'], array_column($result, 'host'));
        $this->assertSame([8443, 443, 9443], array_column($result, 'port'));
        $this->assertSame(false, isset($result[0]['mport']));
        $this->assertSame($tls, $result[0]['tls_settings']);
        $this->assertSame('1000-2000', $nodes[0]['port']);
        $this->assertSame(false, isset($snapshot['entries']));
        $this->assertSame($result, $service->filter($nodes, 'client', \App\Services\SubscribeFormatService::APP_YAML));
        $preview = $service->preview('client', 'meta', $nodes);
        $this->assertSame(array_column($result, 'host'), array_column($preview['nodes'], 'host'));
        $this->assertSame(array_column($result, 'port'), array_column($preview['nodes'], 'port'));
        $this->assertSame(false, isset($preview['nodes'][0]['tls_settings']));
        $this->assertSame([$nodes[3]], $service->filter($nodes, 'other', $format));
        $this->assertSame([$nodes[3]], $service->filter($nodes, 'client', \App\Protocols\Clash::class));
        config(['v2board.subscribe_protocol_enabled' => 0]);
        $this->assertSame($nodes, $service->filter($nodes, 'client', $format));
    }

    public function testEntryValidation()
    {
        foreach ([
            [], ['host' => 'https://a.example'], ['host' => 'bad:443'], ['host' => '*.new.example'],
            ['host' => '999.999.999.999'], ['port' => 0], ['port' => 65536],
            ['host' => 'a.example', 'node' => '15'], ['host' => 'a.example', 'protocol' => 'unknown'],
        ] as $invalid) {
            $this->assertSame([], \App\Services\SubscribeEntryService::decode(json_encode([$invalid])));
        }
    }
}
