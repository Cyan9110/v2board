<?php

namespace App\Console\Commands;

use App\Services\SubscribeIpBuffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class FlushSubscribeIps extends Command
{
    protected $signature = 'subscribe-ip:flush';
    protected $description = '批量写入成功拉取订阅的 IP';

    public function handle(SubscribeIpBuffer $buffer)
    {
        $lock = Cache::store('redis')->lock('subscribe-ip:flush', 1800);
        if (!$lock->get()) return 0;
        try {
            $count = $buffer->flush();
            $this->info("已处理 {$count} 条订阅 IP 汇总记录");
            return 0;
        } catch (\Throwable $error) {
            // QueryException messages can include the full IP batch.
            $message = '订阅 IP 入库失败，请检查 Redis 和 v2_user_subscribe_ip_log 表';
            logger()->error($message, ['error' => get_class($error), 'code' => $error->getCode()]);
            $this->error($message);
            return 1;
        } finally {
            $lock->release();
        }
    }
}
