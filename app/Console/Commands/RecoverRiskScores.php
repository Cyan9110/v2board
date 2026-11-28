<?php

namespace App\Console\Commands;

use App\Services\RiskIpScore;
use Illuminate\Console\Command;

class RecoverRiskScores extends Command
{
    protected $signature = 'risk:recover-scores';
    protected $description = 'Recover due subscription risk scores and release recovered IPs';

    public function handle(RiskIpScore $scores)
    {
        if (config('risk.enabled')) {
            $this->info('Recovered ' . $scores->recoverDue(time()) . ' IP scores.');
        }
        return 0;
    }
}
