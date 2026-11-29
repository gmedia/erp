<?php

namespace App\Health\Checks;

use App\Health\SystemHealthThresholds;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Result;

/**
 * Spatie's ScheduleCheck with the "Scheduler: tidak berjalan lebih dari (menit)" admin setting
 * as the heartbeat age limit, read on every run. The stock check uses a fixed 1 minute, which
 * fails whenever the health check runs right before the next per-minute heartbeat.
 */
class SchedulerHeartbeatHealthCheck extends ScheduleCheck
{
    public function run(): Result
    {
        $this->heartbeatMaxAgeInMinutes(
            SystemHealthThresholds::get(SystemHealthThresholds::SCHEDULER_STALE_MINUTES),
        );

        return parent::run();
    }
}
