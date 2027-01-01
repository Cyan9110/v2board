<?php

namespace App\Services;

use InvalidArgumentException;

class SubscribeEntryService
{
    public static function decode(?string $value): array
    {
        if (!$value) return [];
        $entries = json_decode($value, true);
        if (!is_array($entries)) return [];
        try {
            return self::normalize($entries);
        } catch (InvalidArgumentException $e) {
            // A damaged mapping must not change the original endpoint.
            return [];
        }
    }

    public static function normalize(array $entries): array
    {
        if (count($entries) > 500) throw new InvalidArgumentException('每条规则最多配置 500 条入口映射。');
        $result = [];
        foreach (array_values($entries) as $index => $entry) {
            $prefix = '第 ' . ($index + 1) . ' 条入口映射';
            if (!is_array($entry)) throw new InvalidArgumentException($prefix . '格式错误。');
            $row = [];
            foreach (['protocol', 'node', 'source_host', 'source_port', 'host', 'port'] as $key) {
                $value = $entry[$key] ?? '';
                if (!is_string($value) && !is_int($value)) throw new InvalidArgumentException($prefix . '字段格式错误。');
                $row[$key] = trim((string)$value);
            }
            if ($row['protocol'] !== '' && !in_array($row['protocol'], SubscribeProtocolService::PROTOCOLS, true)) {
                throw new InvalidArgumentException($prefix . '协议无效。');
            }
            if ($row['node'] !== '') {
                $parts = explode(':', $row['node']);
                if (count($parts) !== 2 || !in_array($parts[0], array_merge(['v2node'], SubscribeProtocolService::PROTOCOLS), true)
                    || !preg_match('/^[1-9][0-9]{0,18}$/D', $parts[1])) {
                    throw new InvalidArgumentException($prefix . '节点格式应为 v2node:522 或 trojan:15。');
                }
            }
            foreach (['source_port', 'port'] as $key) {
                if ($row[$key] === '') continue;
                if (!preg_match('/^[1-9][0-9]{0,4}$/D', $row[$key]) || (int)$row[$key] > 65535) {
                    throw new InvalidArgumentException($prefix . '端口须为 1 至 65535 的整数。');
                }
                $row[$key] = (int)$row[$key];
            }
            foreach (['source_host', 'host'] as $key) {
                if ($row[$key] === '') continue;
                $wild = strpos($row[$key], '*.') === 0;
                $host = $wild ? substr($row[$key], 2) : $row[$key];
                if (!$wild && filter_var($host, FILTER_VALIDATE_IP)) {
                    $row[$key] = inet_ntop(inet_pton($host));
                    continue;
                }
                if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                    || preg_match('/^[0-9.]+$/D', $host) || strlen($host) > 253 || substr($host, -1) === '.') {
                    throw new InvalidArgumentException($prefix . '地址应为域名或 IP，不含协议、路径和端口。');
                }
                $row[$key] = strtolower($row[$key]);
            }
            if (strpos($row['host'], '*.') === 0 && strpos($row['source_host'], '*.') !== 0) {
                throw new InvalidArgumentException($prefix . '替换域名后缀时，原地址也需以 *. 开头。');
            }
            if ($row['host'] === '' && $row['port'] === '') {
                throw new InvalidArgumentException($prefix . '请至少填写下发地址或下发端口。');
            }
            $result[] = $row;
        }
        return $result;
    }

    public static function apply(array $server, string $protocol, array $entries): array
    {
        $host = (string)($server['host'] ?? '');
        $original = filter_var($host, FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($host)) : strtolower(rtrim($host, '.'));
        foreach ($entries as $entry) {
            if ($entry['protocol'] !== '' && $entry['protocol'] !== $protocol) continue;
            if ($entry['node'] !== '' && $entry['node'] !== $server['type'] . ':' . ($server['id'] ?? '')) continue;
            if ($entry['source_port'] !== '' && (string)$entry['source_port'] !== (string)($server['port'] ?? '')) continue;
            $source = $entry['source_host'];
            $target = $entry['host'];
            if (strpos($source, '*.') === 0) {
                $suffix = substr($source, 1);
                if (strlen($original) <= strlen($suffix) || substr($original, -strlen($suffix)) !== $suffix) continue;
                if (strpos($target, '*.') === 0) {
                    $target = substr($original, 0, -strlen($suffix)) . substr($target, 1);
                    if (strlen($target) > 253 || !filter_var($target, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) return $server;
                }
            } elseif ($source !== '' && $source !== $original) {
                continue;
            }
            if ($target !== '') $server['host'] = $target;
            if ($entry['port'] !== '') {
                $server['port'] = $entry['port'];
                unset($server['mport']);
            }
            break;
        }
        return $server;
    }
}
