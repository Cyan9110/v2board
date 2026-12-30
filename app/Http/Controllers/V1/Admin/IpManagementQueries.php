<?php

namespace App\Http\Controllers\V1\Admin;

use App\Services\ConnectionIpInfo;
use Illuminate\Support\Facades\DB;

trait IpManagementQueries
{
    private function ipRules(): array
    {
        return [
            'start' => 'nullable|date_format:Y-m-d',
            'end' => 'nullable|date_format:Y-m-d',
            'days' => 'nullable|integer|in:1,7,30',
            'ip' => 'nullable|string|max:64',
            'family' => 'nullable|in:4,6',
            'account' => 'nullable|string|max:255',
            'region' => 'nullable|string|max:100',
            'operator' => 'nullable|string|max:100',
            'min_accounts' => 'nullable|integer|min:1|max:100000000',
            'sort' => 'nullable|in:' . implode(',', self::SORTS),
            'direction' => 'nullable|in:asc,desc',
            'size' => 'nullable|integer|in:10,20,50,100',
            'offset' => 'nullable|integer|min:0|max:100000000',
        ];
    }

    private function filterAddresses($query, array $input): void
    {
        if (trim($input['ip'] ?? '') !== '') $this->filterIp($query, trim($input['ip']));
        if (isset($input['family'])) $query->where('ip', $input['family'] == 6 ? 'like' : 'not like', '%:%');
        $account = trim($input['account'] ?? '');
        if ($account !== '') {
            if (ctype_digit($account)) {
                $query->where('user_id', $account);
            } else {
                $query->whereIn('user_id', DB::table('v2_user')->select('id')->where('email', $account));
            }
        }
    }

    private function ipPage($query, array $input, ConnectionIpInfo $lookup, array $range)
    {
        $size = (int)($input['size'] ?? 20);
        $offset = (int)($input['offset'] ?? 0);
        $region = trim($input['region'] ?? '');
        $operator = trim($input['operator'] ?? '');
        $scan = $region !== '' || $operator !== '';
        $limit = $scan ? 1000 : $size;
        $rows = $query->orderBy($input['sort'] ?? 'last_seen', $input['direction'] ?? 'desc')
            ->orderBy('ip')->offset($offset)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $info = $lookup->lookup($rows->pluck('ip')->all());
        $records = [];
        $processed = 0;
        foreach ($rows as $row) {
            $detail = $info[$row->ip] ?? [];
            $location = implode(' ', array_filter([$detail['country'] ?? '', $detail['province'] ?? '', $detail['city'] ?? '']));
            $network = trim(($detail['operator'] ?? '') . ' ' . ($detail['asn'] ?? ''));
            if (($region === '' || stripos(str_replace(' ', '', $location), str_replace(' ', '', $region)) !== false)
                && ($operator === '' || stripos($network, $operator) !== false)) {
                if (count($records) === $size) {
                    $more = true;
                    break;
                }
                $row->location = $location;
                $row->operator = $detail['operator'] ?? null;
                $row->asn = $detail['asn'] ?? null;
                $records[] = $row;
            }
            $processed++;
        }
        return response()->json(['data' => $range + [
            'records' => $records, 'next' => $more ? $offset + $processed : null,
            'timezone' => config('app.timezone'), 'scanned' => $processed,
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function accountPage($records, array $page)
    {
        $accounts = DB::table('v2_user as u')->leftJoin('v2_plan as p', 'p.id', '=', 'u.plan_id')
            ->whereIn('u.id', $records->pluck('user_id'))
            ->get(['u.id', 'u.email', 'u.banned', 'u.created_at', 'u.expired_at',
                'u.transfer_enable', 'u.u', 'u.d', 'p.name as plan_name'])->keyBy('id');
        foreach ($records as $record) {
            $record->account = $accounts->get($record->user_id);
        }
        $timezone = config('app.timezone');
        return response()->json(['data' => $page + compact('records', 'timezone')])
            ->header('Cache-Control', 'private, no-store');
    }

    private function filterIp($query, string $value): void
    {
        $parts = explode('/', $value, 2);
        $address = @inet_pton($parts[0]);
        if ($address === false) abort(422, '请输入有效的 IP 地址或 CIDR 网段');
        if (!isset($parts[1])) {
            $query->where('ip', inet_ntop($address));
            return;
        }
        $bytes = strlen($address);
        if (!ctype_digit($parts[1]) || (int)$parts[1] > $bytes * 8) abort(422, '网段前缀长度无效');
        $low = $high = '';
        for ($i = 0; $i < $bytes; $i++) {
            $bits = max(0, min(8, (int)$parts[1] - $i * 8));
            $mask = (255 << (8 - $bits)) & 255;
            $low .= chr(ord($address[$i]) & $mask);
            $high .= chr(ord($address[$i]) | (255 ^ $mask));
        }
        $query->whereRaw('LENGTH(INET6_ATON(ip)) = ? AND INET6_ATON(ip) BETWEEN UNHEX(?) AND UNHEX(?)',
            [$bytes, bin2hex($low), bin2hex($high)]);
    }
}
