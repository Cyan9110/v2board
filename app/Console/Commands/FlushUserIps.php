<?php

namespace App\Console\Commands;

use App\Services\UserIpBuffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class FlushUserIps extends Command
{
    protected $signature = 'user-ip:flush';
    protected $description = '批量写入节点上报的用户连接 IP';

    public function handle(UserIpBuffer $buffer)
    {
        $lock = Cache::store('redis')->lock('user-ip:flush', 1800);
        if (!$lock->get()) return 0;
        try {
            $count = $buffer->flush();
            $this->info("已处理 {$count} 条用户 IP 汇总记录");
            return 0;
        } catch (\Throwable $error) {
            // QueryException messages can include the full IP batch.
            $message = '用户连接 IP 入库失败，请检查 Redis 和 v2_user_ip_log 表';
            logger()->error($message, ['error' => get_class($error), 'code' => $error->getCode()]);
            $this->error($message);
            return 1;
        } finally {
            $lock->release();
        }
    }
}
