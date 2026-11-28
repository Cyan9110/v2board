<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RiskControlService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportRiskBans extends Command
{
    protected $signature = 'risk:import-bans {file : JSON snapshot with type, target and expires_at}';
    protected $description = 'Import still-active legacy IP and subscription Token bans';

    public function handle()
    {
        $path = $this->argument('file');
        if (!is_file($path) || !is_readable($path)) {
            $this->error('Cannot read the legacy snapshot.');
            return 1;
        }

        $rows = json_decode(file_get_contents($path), true);
        if (!is_array($rows) || array_values($rows) !== $rows) {
            $this->error('Expected a JSON array of bans.');
            return 1;
        }

        $now = time();
        $imported = DB::transaction(function () use ($rows, $now) {
            $count = 0;
            foreach ($rows as $row) {
                $type = $row['type'] ?? '';
                $target = $row['target'] ?? null;
                $expiry = $row['expires_at'] ?? null;
                if (!is_string($target) || !is_int($expiry) || $expiry <= $now) {
                    continue;
                }

                $userId = null;
                if ($type === 'token' && preg_match('/\A[0-9a-f]{32}\z/i', $target)) {
                    $userId = User::where('token', $target)->value('id');
                    if (!$userId) {
                        continue;
                    }
                    $target = RiskControlService::tokenKey($target);
                } elseif ($type === 'ip' && RiskControlService::normalizeIp($target)) {
                    $target = RiskControlService::normalizeIp($target);
                } else {
                    continue;
                }

                if (DB::table('v2_risk_ban')->where([
                    'type' => $type, 'target' => $target, 'source' => 'legacy', 'expires_at' => $expiry,
                ])->exists()) {
                    continue;
                }
                DB::table('v2_risk_ban')->insert([
                    'type' => $type, 'target' => $target, 'user_id' => $userId,
                    'source' => 'legacy', 'reason' => 'Imported from legacy risk service',
                    'created_at' => $now, 'expires_at' => $expiry,
                ]);
                $count++;
            }
            return $count;
        });

        $this->info("Imported {$imported} of " . count($rows) . ' rows. Unmatched or expired bans were skipped.');
        return 0;
    }
}
