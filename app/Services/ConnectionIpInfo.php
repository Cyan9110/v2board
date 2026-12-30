<?php

namespace App\Services;

use App\Jobs\CacheConnectionIpJob;
use Illuminate\Support\Facades\Cache;
use MaxMind\Db\Reader;
use ip2region\xdb\IPv4;
use ip2region\xdb\IPv6;
use ip2region\xdb\Searcher;

class ConnectionIpInfo
{
    private const CARRIERS = [
        'chinatelecom.com.cn' => '中国电信',
        'chinatelecom.com' => '中国电信',
        'chinamobile.com' => '中国移动',
        '10086.cn' => '中国移动',
        'chinaunicom.cn' => '中国联通',
        'chinaunicom.com.cn' => '中国联通',
        'chinaunicom.com' => '中国联通',
        'chinaunicomglobal.com' => '中国联通国际',
        'chinaunicom.com.hk' => '中国联通国际',
        '10010.com' => '中国联通',
    ];

    private const TTL = 604800;
    private const UNKNOWN_TTL = 3600;

    private function keys(array $addresses): array
    {
        $dir = storage_path('app/ipdb');
        $versions = [];
        foreach ([$dir . '/ip2region_v4.xdb', $dir . '/ip2region_v6.xdb', config('risk.mmdb')] as $file) {
            if ($file) clearstatcache(true, $file);
            $versions[] = $file && is_readable($file) ? filemtime($file) . '-' . filesize($file) : '-';
        }
        $prefix = 'v2board:{ip-info}:v2:' . implode(':', $versions) . ':';
        $keys = [];
        foreach ($addresses as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $keys[$ip] = $prefix . hash('sha256', inet_pton($ip));
            }
        }
        return $keys;
    }

    private function read(array $keys): array
    {
        $cached = Cache::store('redis')->many(array_values($keys));
        $missing = [];
        foreach ($keys as $ip => $key) {
            if (!isset($cached[$key])) $missing[$key] = $ip;
        }
        return [$cached, $missing];
    }

    public function enqueue(array $addresses): void
    {
        $keys = $this->keys($addresses);
        if (!$keys) return;
        [, $missing] = $this->read($keys);
        if ($missing) CacheConnectionIpJob::dispatch(array_values($missing));
    }

    public function lookup(array $addresses): array
    {
        try {
            return $this->warm($addresses);
        } catch (\Throwable $error) {
            // The offline databases remain usable when Redis is unavailable.
            report($error);
            return $this->resolve($addresses);
        }
    }

    public function warm(array $addresses): array
    {
        $keys = $this->keys($addresses);
        if (!$keys) return [];
        [$cached, $missing] = $this->read($keys);
        if ($missing) {
            $store = Cache::store('redis');
            $resolved = $this->resolve(array_values($missing));
            $known = $unknown = [];
            foreach ($missing as $key => $ip) {
                $detail = $resolved[$ip] ?? [];
                $cached[$key] = $detail;
                if (empty($detail['country'])) $unknown[$key] = $detail;
                else $known[$key] = $detail;
            }
            if ($known) $store->putMany($known, min(self::TTL, UserIpBuffer::retentionDays() * 86400));
            if ($unknown) $store->putMany($unknown, self::UNKNOWN_TTL);
        }
        $result = [];
        foreach ($keys as $ip => $key) {
            if ($cached[$key]) $result[$ip] = $cached[$key];
        }
        return $result;
    }

    private function resolve(array $addresses): array
    {
        $addresses = array_unique($addresses);
        $result = $this->lookupAsn($addresses);
        $groups = [];
        foreach ($addresses as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) $groups[strpos($ip, ':') === false ? 4 : 6][] = $ip;
        }
        $dir = storage_path('app/ipdb');
        $searcher = resource_path('ip2region/Searcher.class.php');
        if (!is_readable($searcher)) return $result;
        require_once $searcher;
        foreach ($groups as $version => $ips) {
            $file = $dir . "/ip2region_v{$version}.xdb";
            if (!is_readable($file)) continue;
            try {
                $reader = Searcher::newWithFileOnly($version === 4 ? IPv4::default() : IPv6::default(), $file);
            } catch (\Throwable $error) {
                continue;
            }
            try {
                foreach ($ips as $ip) {
                    try {
                        $parts = explode('|', $reader->search($ip));
                        if (count($parts) !== 5) continue;
                        [$country, $province, $city, $isp, $code] = $parts;
                        if ($country === 'Reserved') {
                            $result[$ip] = ['country' => '保留地址', 'operator' => null, 'asn' => null];
                            continue;
                        }
                        $fallback = $result[$ip] ?? [];
                        $location = $this->describe(['country' => $country, 'country_code' => $code]);
                        $carrier = ['电信' => '中国电信', '联通' => '中国联通', '移动' => '中国移动'];
                        $result[$ip] = [
                            'country' => ($location['country'] ?: null) ?? $fallback['country'] ?? null,
                            'province' => $province ?: null,
                            'city' => $city !== $province ? ($city ?: null) : null,
                            'operator' => $isp ? ($carrier[$isp] ?? $isp) : ($fallback['operator'] ?? null),
                            'asn' => $fallback['asn'] ?? null,
                        ];
                    } catch (\Throwable $error) {
                        // A failed lookup keeps the IPinfo fallback for this address.
                    }
                }
            } finally {
                $reader->close();
            }
        }
        return $result;
    }

    private function lookupAsn(array $addresses): array
    {
        $result = [];
        if (!$addresses) return $result;
        try {
            if (RiskControlService::mmdbStatus() !== 'readable') return $result;
            $reader = new Reader(config('risk.mmdb'));
            try {
                foreach (array_unique($addresses) as $ip) {
                    if (!filter_var($ip, FILTER_VALIDATE_IP)) continue;
                    try {
                        $record = $reader->get($ip) ?? [];
                        $result[$ip] = $this->describe($record);
                    } catch (\Throwable $error) {
                        // An unreadable record must not interrupt the rest of the page.
                        $result[$ip] = null;
                    }
                }
            } finally {
                $reader->close();
            }
        } catch (\Throwable $error) {
            // Statistics remain available when the local reader or database is unavailable.
        }
        return $result;
    }

    private function describe(array $record): array
    {
        $code = strtoupper($record['country_code'] ?? '');
        $country = ['CN' => '中国', 'HK' => '中国香港', 'MO' => '中国澳门', 'TW' => '中国台湾'][$code] ?? null;
        if (!$country && preg_match('/^[A-Z]{2}$/D', $code) && class_exists(\Locale::class)) {
            $country = \Locale::getDisplayRegion('und-' . $code, 'zh_CN');
        }
        $domain = strtolower($record['as_domain'] ?? '');
        return [
            'country' => $country ?: ($record['country'] ?? null),
            'operator' => self::CARRIERS[$domain] ?? ($record['as_name'] ?? null),
            'asn' => $record['asn'] ?? null,
        ];
    }
}
