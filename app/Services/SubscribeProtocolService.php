<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SubscribeProtocolService
{
    public const PROTOCOLS = [
        'shadowsocks', 'vmess', 'vless', 'trojan', 'anytls', 'tuic', 'hysteria', 'hysteria2',
    ];

    private const LABELS = [
        'shadowsocks' => 'Shadowsocks', 'vmess' => 'VMess', 'vless' => 'VLESS',
        'trojan' => 'Trojan', 'anytls' => 'AnyTLS', 'tuic' => 'TUIC',
        'hysteria' => 'Hysteria', 'hysteria2' => 'Hysteria2',
    ];

    public static function nameMode(): string
    {
        return config('v2board.subscribe_protocol_name_mode', 'duplicate');
    }

    public static function enabled(): bool
    {
        return (int)config('v2board.subscribe_protocol_enabled', 0) === 1;
    }

    public static function defaults(): array
    {
        $values = config('v2board.subscribe_default_protocols', ['trojan']);
        return is_array($values) ? array_values(array_intersect(self::PROTOCOLS, $values)) : [];
    }

    // Only narrow the list already authorized by ServerService.
    public function filter(array $servers, ?string $userAgent = null, ?string $format = null): array
    {
        if (!$servers || !self::enabled()) {
            return $servers;
        }

        return $this->evaluate($servers, trim((string)$userAgent), $format)['servers'];
    }

    // Capture the same decision used for rendering, before adding traffic reminder nodes.
    public function delivery(array $servers, string $ua, string $format): array
    {
        $enabled = self::enabled();
        $rule = null;
        $fallback = false;
        if ($enabled && $servers) {
            $result = $this->evaluate($servers, trim($ua), $format);
            $servers = $result['servers'];
            $rule = $result['rule'];
            $fallback = $result['fallback'];
        }

        $types = [];
        foreach ($servers as $server) {
            $type = self::protocol($server);
            if (!isset(self::LABELS[$type])) continue;
            if (!$enabled && !SubscribeFormatService::supports($format, $type, $server, false)) continue;
            $types[$type] = true;
        }
        // Canonical order prevents a node reorder from splitting identical history.
        $snapshot = [
            'enabled' => $enabled,
            'rule_id' => $rule['id'] ?? null,
            'rule_name' => $rule['name'] ?? null,
            'fallback' => $fallback,
            'protocols' => array_values(array_intersect_key(self::LABELS, $types)),
        ];
        return [$servers, $snapshot];
    }

    // A null list means a UA-only test. An empty list is a real account with no nodes.
    public function preview(string $ua, ?string $flag, ?array $servers, bool $app = false): array
    {
        $format = $app ? SubscribeFormatService::APP_YAML
            : SubscribeFormatService::resolve($flag ?? $ua, $ua, true);
        $result = $this->evaluate($servers, trim($ua), $format);
        $selected = $result['servers'];
        unset($result['servers']);
        $result['enabled'] = self::enabled();
        $result['format'] = $app ? 'App YAML' : basename(str_replace('\\', '/', $format));
        $result['available'] = $servers === null ? null : $this->counts($servers);
        $result['delivered'] = $selected === null ? null : $this->counts($selected);
        // Only show the final public endpoint when previewing an entry policy.
        $showEntry = !empty($result['rule']['entries']);
        $result['nodes'] = $selected === null ? null : array_map(static function ($server) use ($showEntry) {
            $node = [
                'id' => $server['id'],
                'type' => $server['type'],
                'protocol' => self::protocol($server),
                'name' => $server['name'],
            ];
            if ($showEntry) {
                $node['host'] = $server['host'] ?? '';
                $node['port'] = $server['port'] ?? '';
            }
            return $node;
        }, $selected);
        return $result;
    }

    private function counts(array $servers): array
    {
        $counts = [];
        foreach ($servers as $server) {
            $type = self::protocol($server);
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }
        return $counts;
    }

    private function evaluate(?array $servers, string $ua, ?string $format): array
    {
        $rule = $ua === '' ? null : $this->matchingRule($ua);
        $requested = $rule['protocols'] ?? self::defaults();
        $effective = $requested;
        $selected = null;
        $fallback = null;
        if ($servers !== null) {
            $selected = $this->selectServers($servers, $requested, $format);
            $fallback = !$selected && !empty($rule['fallback']);
            if ($fallback) {
                $effective = self::defaults();
                $selected = $this->selectServers($servers, $effective, $format);
            }
            if (!$fallback && !empty($rule['entries'])) {
                foreach ($selected as $key => $server) {
                    $selected[$key] = SubscribeEntryService::apply($server, self::protocol($server), $rule['entries']);
                }
            }
            $selected = $this->displayNames($selected);
        }
        return [
            'rule' => $rule,
            'requested' => $requested,
            'effective' => $effective,
            'fallback' => $fallback,
            'servers' => $selected,
        ];
    }

    private function matchingRule(string $ua): ?array
    {
        foreach ($this->enabledRules() as $rule) {
            $expression = $this->matchingExpression($rule->ua_regex, $ua);
            if ($expression === null) continue;

            $protocols = json_decode($rule->protocols);
            if (!is_array($protocols)) continue;
            $allowed = array_filter($protocols, static function ($protocol) {
                return in_array($protocol, self::PROTOCOLS, true);
            });
            if (!$allowed) continue;
            return [
                'id' => $rule->id ?? null,
                'name' => $rule->name ?? '',
                'sort' => $rule->sort ?? null,
                'expression' => $expression,
                'entries' => empty($rule->entries) ? [] : SubscribeEntryService::decode($rule->entries),
                'protocols' => array_values($allowed),
                'fallback' => (bool)$rule->fallback,
            ];
        }
        return null;
    }

    protected function enabledRules(): iterable
    {
        return DB::table('v2_subscribe_protocol_rule')
            ->where('enable', 1)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'name', 'sort', 'ua_regex', 'protocols', 'fallback', 'entries']);
    }

    private function matchingExpression(string $expressions, string $userAgent): ?string
    {
        foreach (SubscribeAccessService::userAgentExpressions($expressions) as $expression) {
            $pattern = SubscribeAccessService::userAgentPattern($expression);
            if ($pattern !== null && @preg_match($pattern, $userAgent) === 1) {
                return $expression;
            }
        }
        return null;
    }

    private function selectServers(array $servers, array $allowed, ?string $format): array
    {
        return array_values(array_filter($servers, static function (array $server) use ($allowed, $format) {
            $type = self::protocol($server);
            return in_array($type, $allowed, true)
                && ($format === null || SubscribeFormatService::supports($format, $type, $server));
        }));
    }

    private static function protocol(array $server): ?string
    {
        $type = $server['type'] ?? null;
        if ($type === 'v2node') {
            $type = $server['protocol'] ?? null;
        }
        if ($type === 'hysteria' && (int)($server['version'] ?? 1) === 2) {
            return 'hysteria2';
        }
        return $type;
    }

    // Count only the nodes that survived permissions, format checks and fallback.
    private function displayNames(array $servers): array
    {
        if (!$servers) return [];

        $mode = self::nameMode();
        $counts = [];
        $types = [];
        foreach ($servers as $server) {
            if (!isset($server['name'])) continue;
            $name = trim($server['name']);
            $counts[$name] = ($counts[$name] ?? 0) + 1;
            $types[self::protocol($server)] = true;
        }

        $showAll = $mode === 'always' || ($mode === 'multiple' && count($types) > 1);
        $used = [];
        $next = [];
        foreach ($servers as $index => $server) {
            if (!isset($server['name'])) continue;
            $original = trim($server['name']);
            $base = $original;
            if ($showAll || ($mode === 'duplicate' && $counts[$original] > 1)) {
                $suffix = '[' . self::LABELS[self::protocol($server)] . ']';
                if (strcasecmp(substr($base, -strlen($suffix)), $suffix) !== 0) {
                    $base .= ' ' . $suffix;
                }
            }

            // Reserve existing names, including manually entered labels and numbers.
            $name = $base;
            if (isset($used[$name]) || ($name !== $original && isset($counts[$name]))) {
                $number = $next[$base] ?? 2;
                do {
                    $name = $base . ' (' . $number++ . ')';
                } while (isset($counts[$name]) || isset($used[$name]));
                $next[$base] = $number;
            }
            $used[$name] = true;
            $servers[$index]['name'] = $name;
        }
        return $servers;
    }
}
