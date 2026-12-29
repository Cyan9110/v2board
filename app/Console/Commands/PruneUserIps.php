<?php

namespace App\Console\Commands;

use App\Services\UserIpBuffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneUserIps extends Command
{
    protected $signature = 'user-ip:prune {--dry-run : 仅统计过期记录，不执行删除}';
    protected $description = '按后台保存期限清理用户连接 IP 历史记录';

    private const BATCH_SIZE = 2000;

    public function handle()
    {
        if (!Schema::hasTable('v2_user_ip_log')) {
            $this->warn('用户 IP 历史表尚未创建，已跳过清理');
            return 0;
        }

        $cutoff = UserIpBuffer::cutoffDate();
        $expired = DB::table('v2_user_ip_log')->where('record_date', '<', $cutoff);
        if ($this->option('dry-run')) {
            $this->info("{$cutoff} 之前的过期记录共 " . $expired->count() . ' 条，未删除');
            return 0;
        }

        $total = 0;
        do {
            $deleted = (clone $expired)->orderBy('record_date')->orderBy('id')
                ->limit(self::BATCH_SIZE)->delete();
            $total += $deleted;
        } while ($deleted === self::BATCH_SIZE);

        $this->info("已删除 {$cutoff} 之前的用户 IP 记录 {$total} 条");
        return 0;
    }
}
