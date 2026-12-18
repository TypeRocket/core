<?php
namespace TypeRocket\Services;

use TypeRocket\Core\Config;
use TypeRocket\Utility\Jobs\Queue;

class JobQueueRunner extends Service
{
    public const ALIAS = 'tr-job-queue';

    protected $singleton = true;

    public function __construct()
    {

        if(wp_installing()) {
           return;
        }

        $queueConfig = Config::getFromContainer()->locate('queue') ?? [];

        require_once ( Config::getFromContainer()->locate('paths.vendor') . "/woocommerce/action-scheduler/action-scheduler.php" );

        $queueConfigActionScheduler = $queueConfig['action_scheduler'];
        add_filter( 'action_scheduler_retention_period', function($time) use ($queueConfigActionScheduler) {
            return (int) $queueConfigActionScheduler['retention_period'];
        });

        add_filter('action_scheduler_failure_period', function($time) use ($queueConfigActionScheduler) {
            return (int) $queueConfigActionScheduler['failure_period'];
        });

        add_filter('action_scheduler_timeout_period', function($time) use ($queueConfigActionScheduler) {
            return (int) $queueConfigActionScheduler['timeout_period'];
        });

        /**
         * Action Scheduler 4+ purges failed actions on its own. Keep failed
         * actions, as earlier versions did, unless a retention period is set
         * with queue.action_scheduler.failed_retention_period (in seconds).
         */
        $failedRetentionPeriod = $queueConfigActionScheduler['failed_retention_period'] ?? null;

        add_filter('action_scheduler_enable_failed_action_cleanup', function($enabled) use ($failedRetentionPeriod) {
            return is_numeric($failedRetentionPeriod) ? $enabled : false;
        });

        add_filter('action_scheduler_retention_period_for_failed', function($time) use ($failedRetentionPeriod) {
            return is_numeric($failedRetentionPeriod) ? (int) $failedRetentionPeriod : $time;
        });

        /**
         * array $jobList
         */
        foreach ($queueConfig['jobs'] as $jobClass) {
            Queue::registerJob($jobClass);
        }
    }

    public function register() : Service
    {
        return $this;
    }
}