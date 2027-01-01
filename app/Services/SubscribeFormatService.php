<?php

namespace App\Services;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\ClashNyanpasu;
use App\Protocols\ClashVerge;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\SagerNet;
use App\Protocols\Shadowsocks;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;

class SubscribeFormatService
{
    public const APP_YAML = 'app-yaml';

    // Restrictions of the actual encoders. URI formats share Helper::buildUri.
    private const TYPES = [
        self::APP_YAML => ['shadowsocks', 'vmess', 'trojan', 'anytls'],
        Clash::class => ['shadowsocks', 'vmess', 'trojan'],
        Shadowsocks::class => ['shadowsocks'],
        Loon::class => ['shadowsocks', 'vmess', 'vless', 'trojan', 'hysteria2', 'anytls'],
        Surge::class => ['shadowsocks', 'vmess', 'trojan', 'hysteria2', 'anytls'],
        Surfboard::class => ['shadowsocks', 'vmess', 'trojan', 'anytls'],
        QuantumultX::class => ['shadowsocks', 'vmess', 'vless', 'trojan', 'anytls'],
        SingboxOld::class => ['shadowsocks', 'vmess', 'vless', 'trojan', 'tuic', 'hysteria', 'hysteria2'],
    ];

    public static function resolve(string $flag, string $ua, ?bool $enabled = null): string
    {
        $flag = strtolower($flag);
        $enabled = $enabled ?? SubscribeProtocolService::enabled();
        if (strpos($flag, 'sing') !== false) {
            if (!$enabled) {
                return preg_match('/sing-box\s+([0-9.]+)/i', $flag, $match) && $match[1] >= '1.12.0'
                    ? Singbox::class : SingboxOld::class;
            }
            // An explicit unversioned flag can still carry a version in the real UA.
            $pattern = '~sing[ -]?box[ /]+v?(\d+\.\d+(?:\.\d+)?)~i';
            if (preg_match($pattern, $flag, $match) || preg_match($pattern, $ua, $match)) {
                $version = substr_count($match[1], '.') === 1 ? $match[1] . '.0' : $match[1];
                if (version_compare($version, '1.12.0', '>=')) {
                    return Singbox::class;
                }
            }
            return SingboxOld::class;
        }
        if ($enabled) {
            // Keep YAML for explicit Clash URLs while honoring known Meta clients.
            if (preg_match('/^(?:mihomo|flclash)/', $flag)
                || ($flag === 'clash' && preg_match('/^(?:mihomo|flclash|clash[. _-]*(?:meta|verge|nyanpasu))/i', $ua))) {
                return ClashMeta::class;
            }
            if (preg_match('/^quantumult\s*x/', $flag)) {
                return QuantumultX::class;
            }
        }
        if ($flag !== '') {
            foreach (array_reverse(glob(app_path('Protocols') . '/*.php')) as $file) {
                $class = 'App\\Protocols\\' . basename($file, '.php');
                if (strpos($flag, get_class_vars($class)['flag']) !== false) {
                    return $class;
                }
            }
        }
        return General::class;
    }

    public static function supports(string $format, string $type, array $server, bool $applyPolicy = true): bool
    {
        // With filtering off, report what the legacy encoder emits even for older clients.
        if (!$applyPolicy && $type === 'anytls' && $format === Clash::class) return true;
        if (!$applyPolicy && $format === Shadowsocks::class && $server['type'] === 'v2node') return false;
        if (isset(self::TYPES[$format]) && !in_array($type, self::TYPES[$format], true)) {
            return false;
        }
        $network = $server['network'] ?? 'tcp';
        if ($applyPolicy && $type === 'anytls') {
            $tls = (int)($server['tls'] ?? 1);
            if (!in_array($tls, [1, 2], true) || !in_array($network, ['tcp', ''], true)) {
                return false;
            }
            if ($tls === 2) {
                $settings = $server['tls_settings'] ?? $server['tlsSettings'] ?? [];
                if (empty($settings['public_key']) || in_array($format, [
                    self::APP_YAML, ClashMeta::class, ClashVerge::class, ClashNyanpasu::class, Stash::class,
                    Loon::class, Surge::class, Surfboard::class, QuantumultX::class,
                ], true)) {
                    return false;
                }
            }
        }
        if ($type === 'shadowsocks' && in_array($format, [self::APP_YAML, Clash::class, Shadowsocks::class, Surfboard::class], true)) {
            return in_array($server['cipher'] ?? '', [
                'aes-128-gcm', 'aes-192-gcm', 'aes-256-gcm', 'chacha20-ietf-poly1305',
            ], true);
        }
        if ($format === Loon::class) {
            if ($type === 'vless') return in_array($server['network'] ?? null, ['tcp', 'ws'], true);
            if ($type === 'trojan') return $network !== 'grpc';
        }
        if ($format === QuantumultX::class && in_array($network, ['grpc', 'httpupgrade', 'xhttp'], true)) {
            return false;
        }
        return $format !== SagerNet::class || $server['type'] !== 'hysteria';
    }
}
