<?php

namespace App\Jobs;

use App\Services\ConnectionIpInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class CacheConnectionIpJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $backoff = 30;
    protected $addresses;

    public function __construct(array $addresses)
    {
        $this->onConnection('redis')->onQueue('stat');
        $this->addresses = $addresses;
    }

    public function handle(ConnectionIpInfo $lookup): void
    {
        // Another flush or an admin query may already have populated these keys.
        $lookup->warm($this->addresses);
    }
}
