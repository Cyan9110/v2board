<?php

namespace App\Services;

use MaxMind\Db\Reader;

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

    public function lookup(array $addresses): array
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
        if (!$country && $code && class_exists(\Locale::class)) {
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
