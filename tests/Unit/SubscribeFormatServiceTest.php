<?php

namespace Tests\Unit;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowsocks;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Services\SubscribeFormatService;
use App\Services\SubscribeProtocolService;
use App\Utils\Helper;
use Tests\TestCase;

class SubscribeFormatServiceTest extends TestCase
{
    public function testFormatResolution()
    {
        config(['v2board.subscribe_protocol_enabled' => 1]);
        foreach ([
            ['Mihomo/1.19', ClashMeta::class],
            ['FlClash/0.8', ClashMeta::class],
            ['Clash/1.18', Clash::class],
            ['Quantumult X/1.0', QuantumultX::class],
            ['sing-box/1.12.0', Singbox::class],
            ['sing-box 1.9.9', SingboxOld::class],
            ['HiddifyNext/2.7.0 (ios) like ClashMeta v2ray sing-box', SingboxOld::class],
            ['unknown', General::class],
        ] as [$ua, $expected]) {
            $this->assertSame($expected, SubscribeFormatService::resolve($ua, $ua));
        }
        $this->assertSame(Singbox::class, SubscribeFormatService::resolve('sing-box', 'sing-box/1.13.1'));
        $this->assertSame(ClashMeta::class, SubscribeFormatService::resolve('clash', 'Mihomo/1.19'));
        $this->assertSame(General::class, SubscribeFormatService::resolve('general', 'Mihomo/1.19'));
        config(['v2board.subscribe_protocol_enabled' => 0]);
        $this->assertSame(General::class, SubscribeFormatService::resolve('mihomo', 'mihomo'));
    }

    public function testCompatibilityBeforeFallback()
    {
        config(['v2board.subscribe_protocol_enabled' => 1, 'v2board.subscribe_default_protocols' => ['trojan']]);
        $service = new class extends SubscribeProtocolService {
            public $fallback = true;
            protected function enabledRules(): iterable
            {
                yield (object)['ua_regex' => '^client', 'protocols' => '["anytls"]', 'fallback' => $this->fallback];
            }
        };
        $trojan = ['type' => 'trojan'];
        $any = ['type' => 'v2node', 'protocol' => 'anytls'];
        $nodes = [$any, $trojan];
        foreach ([Clash::class, SingboxOld::class] as $format) {
            $this->assertSame([$trojan], $service->filter($nodes, 'client', $format));
        }
        $this->assertSame([], $service->filter($nodes, 'client', Shadowsocks::class));
        $this->assertSame([$any], $service->filter($nodes, 'client', ClashMeta::class));
        $reality = $any + ['tls' => 2, 'tls_settings' => ['public_key' => 'test']];
        $this->assertSame([$trojan], $service->filter([$reality, $trojan], 'client', ClashMeta::class));
        $this->assertSame([$reality], $service->filter([$reality, $trojan], 'client', Singbox::class));
        $this->assertSame([$trojan], $service->filter([$any + ['network' => 'ws'], $trojan], 'client', Singbox::class));
        $service->fallback = false;
        $this->assertSame([], $service->filter($nodes, 'client', SingboxOld::class));
        config(['v2board.subscribe_default_protocols' => ['anytls', 'trojan']]);
        $this->assertSame([$trojan], $service->filter($nodes, 'other', SingboxOld::class));
        $this->assertSame($nodes, $service->filter($nodes, 'other', Singbox::class));
    }

    public function testAnyTlsOutput()
    {
        $node = [
            'type' => 'anytls', 'host' => '2001:db8::1', 'name' => 'test', 'port' => '443',
            'tls_settings' => ['server_name' => 'edge.example', 'fingerprint' => 'firefox'],
            'network' => 'tcp', 'network_settings' => ['header' => ['request' => ['path' => ['/']]]],
        ];
        $encoder = new class(['uuid' => 'demo'], [$node]) extends Singbox {
            public function first() { return $this->buildProxies()[0]; }
        };
        $outbound = $encoder->first();
        $this->assertSame(false, isset($outbound['transport']));
        $this->assertSame(443, $outbound['server_port']);
        $this->assertSame('edge.example', $outbound['tls']['server_name']);
        $this->assertSame('firefox', ClashMeta::buildAnyTLS('demo', $node)['client-fingerprint']);
        $this->assertSame(0, strpos(Helper::buildUri('demo', $node), 'anytls://demo@[2001:db8::1]:443/'));
    }
}
