<?php

namespace App\Console\Commands;

use App\Services\SubscribeIpBuffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneSubscribeIps extends Command
{
    protected $signature = 'subscribe-ip:prune {--dry-run : 仅统计过期记录，不执行删除}';
    protected $description = '按后台保存期限清理订阅 IP 历史记录';

    private const BATCH_SIZE = 2000;

    public function handle()
    {
        if (!Schema::hasTable('v2_user_subscribe_ip_log')) {
            $this->warn('订阅 IP 历史表尚未创建，已跳过清理');
            return 0;
        }

        $cutoff = SubscribeIpBuffer::cutoffDate();
        $expired = DB::table('v2_user_subscribe_ip_log')->where('record_date', '<', $cutoff);
        if ($this->option('dry-run')) {
            $this->info("{$cutoff} 之前的过期记录共 " . $expired->count() . ' 条，未删除');
            return 0;
        }

        if (!SubscribeIpBuffer::autoPrune()) {
            $this->info('订阅 IP 自动清理已关闭，未删除记录');
            return 0;
        }

        $total = 0;
        do {
            $deleted = (clone $expired)->orderBy('record_date')->orderBy('id')
                ->limit(self::BATCH_SIZE)->delete();
            $total += $deleted;
        } while ($deleted === self::BATCH_SIZE);

        $this->info("已删除 {$cutoff} 之前的订阅 IP 记录 {$total} 条");
        return 0;
    }
}
