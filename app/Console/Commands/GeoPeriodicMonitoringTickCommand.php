<?php

namespace App\Console\Commands;

use App\Services\Geo\Monitoring\ProjectPeriodicMonitoringService;
use Illuminate\Console\Command;

/**
 * GEO-09：预算受控的项目定时周期巡检与异动告警调度命令。
 */
class GeoPeriodicMonitoringTickCommand extends Command
{
    protected $signature = 'geo:monitoring-tick';

    protected $description = '执行到点的项目周期巡检（预算冻结、未知熔断、零费用外链复核与仅异动告警）';

    public function handle(ProjectPeriodicMonitoringService $service): int
    {
        $result = $service->tickDueSchedules();
        $this->info(sprintf(
            'geo:monitoring-tick due=%d executed=%d skipped=%d',
            $result['due_count'],
            $result['executed_count'],
            $result['skipped_count'],
        ));

        return Command::SUCCESS;
    }
}
