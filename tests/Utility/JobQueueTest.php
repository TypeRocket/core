<?php
declare(strict_types=1);

namespace Utility;

use PHPUnit\Framework\TestCase;
use TypeRocket\Core\Config;
use TypeRocket\Utility\Jobs\Interfaces\AllowOneInSchedule;
use TypeRocket\Utility\Jobs\Interfaces\WithoutOverlapping;
use TypeRocket\Utility\Jobs\Job;
use TypeRocket\Utility\Jobs\Queue;

/**
 * Records what the test jobs do so the tests can assert on it.
 */
class JobQueueRecorder
{
    public static array $events = [];

    public static function add(string $event, $data = null): void
    {
        static::$events[] = [$event, $data];
    }

    public static function get(string $event): array
    {
        return array_values(array_map(
            fn($e) => $e[1],
            array_filter(static::$events, fn($e) => $e[0] === $event)
        ));
    }

    public static function count(string $event): int
    {
        return count(static::get($event));
    }
}

class JobQueuePlainJob extends Job
{
    public function handle()
    {
        JobQueueRecorder::add('plain.handle', [
            'payload' => $this->payload,
            'id' => $this->id,
            'action' => $this->action,
            'context' => $this->context,
        ]);
    }
}

class JobQueueDelayedJob extends Job
{
    const DELAY = 3600;

    public function handle()
    {
        JobQueueRecorder::add('delayed.handle');
    }
}

class JobQueueLoggingJob extends Job
{
    public function handle()
    {
        JobQueueRecorder::add('logging.log_id', $this->logToAction('note from job'));
    }
}

class JobQueueFailingJob extends Job
{
    public function handle()
    {
        throw new \RuntimeException('job went wrong');
    }

    public function failed(array $data)
    {
        JobQueueRecorder::add('failing.failed', $data);
    }
}

class JobQueueOneJob extends Job implements AllowOneInSchedule
{
    public function handle()
    {
        JobQueueRecorder::add('one.handle', $this->payload);
    }

    public function alreadyScheduled($firstFoundActionId)
    {
        JobQueueRecorder::add('one.alreadyScheduled', $firstFoundActionId);
    }
}

class JobQueueNoOverlapJob extends Job implements WithoutOverlapping
{
    public function handle()
    {
        JobQueueRecorder::add('nooverlap.handle', $this->payload);
    }

    public function postponed($newActionId)
    {
        JobQueueRecorder::add('nooverlap.postponed', $newActionId);
    }
}

class JobQueueNoOverlapNoPostponeJob extends Job implements WithoutOverlapping
{
    public function handle()
    {
        JobQueueRecorder::add('nopostpone.handle', $this->payload);
    }

    public function willPostpone(): bool
    {
        return false;
    }

    public function postponed($newActionId)
    {
        JobQueueRecorder::add('nopostpone.postponed', $newActionId);
    }
}

class JobQueueNoOverlapEndsOtherJob extends Job implements WithoutOverlapping
{
    public static $running = null;

    public function handle()
    {
        JobQueueRecorder::add('endsother.handle', $this->payload);
    }

    public function postponed($newActionId)
    {
        JobQueueRecorder::add('endsother.postponed', $newActionId);

        // The other job finishes, so the next attempt can run.
        if (static::$running) {
            \ActionScheduler::store()->delete_action(static::$running);
            static::$running = null;
        }
    }
}

class JobQueueTwiceRegisteredJob extends Job
{
    public function handle()
    {
        JobQueueRecorder::add('twice.handle');
    }
}

class JobQueueSyncJob extends Job
{
    public function handle()
    {
        JobQueueRecorder::add('sync.handle', $this->payload);
    }
}

class JobQueueNotAJob
{
    public function __construct($payload = [])
    {
    }
}

class JobQueueTest extends TestCase
{
    protected const JOBS = [
        JobQueuePlainJob::class,
        JobQueueDelayedJob::class,
        JobQueueLoggingJob::class,
        JobQueueFailingJob::class,
        JobQueueOneJob::class,
        JobQueueNoOverlapJob::class,
        JobQueueNoOverlapNoPostponeJob::class,
        JobQueueNoOverlapEndsOtherJob::class,
        JobQueueTwiceRegisteredJob::class,
        JobQueueNotAJob::class,
    ];

    private \Closure $queueRunnerTimeLimit;

    protected function setUp(): void
    {
        // Action Scheduler counts time since the runner was created. Earlier tests
        // can use enough of the default budget to stop a batch after its first job.
        $this->queueRunnerTimeLimit = static fn(): int => 5 * MINUTE_IN_SECONDS;
        add_filter('action_scheduler_queue_runner_time_limit', $this->queueRunnerTimeLimit);

        JobQueueRecorder::$events = [];

        foreach (static::JOBS as $job) {
            Queue::registerJob($job);
        }

        $this->deleteTestActions();
    }

    protected function tearDown(): void
    {
        remove_filter('action_scheduler_queue_runner_time_limit', $this->queueRunnerTimeLimit);
        $this->deleteTestActions();
    }

    protected function hook(string $class): string
    {
        return 'typerocket_job.' . $class;
    }

    /**
     * Remove every action made by these tests, whatever its status.
     */
    protected function deleteTestActions(): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'actionscheduler_actions';
        $like = $wpdb->esc_like('typerocket_job.Utility\\JobQueue') . '%';
        $ids = $wpdb->get_col($wpdb->prepare("SELECT action_id FROM {$table} WHERE hook LIKE %s", $like));

        foreach ($ids as $id) {
            \ActionScheduler::store()->delete_action($id);
        }

        $this->flushStore();
    }

    protected function flushStore(): void
    {
        // Action Scheduler 4.1+ caches some lookups.
        if (method_exists(\ActionScheduler::store(), 'flush_caches')) {
            \ActionScheduler::store()->flush_caches();
        }
    }

    protected function actionExists($id): bool
    {
        global $wpdb;

        $table = $wpdb->prefix . 'actionscheduler_actions';

        return (bool) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE action_id = %d", $id));
    }

    protected function actionStatus($id): string
    {
        $this->flushStore();

        return \ActionScheduler::store()->get_status($id);
    }

    protected function scheduledTime($id): int
    {
        return (int) \ActionScheduler::store()->fetch_action($id)->get_schedule()->get_date()->format('U');
    }

    protected function ids(string $class, array $statuses): array
    {
        return array_map('intval', as_get_scheduled_actions([
            'hook' => $this->hook($class),
            'status' => $statuses,
            'per_page' => -1,
        ], 'ids'));
    }

    protected function logMessages($id): array
    {
        return array_map(
            fn($log) => $log->get_message(),
            \ActionScheduler_Logger::instance()->get_logs($id)
        );
    }

    /**
     * Mark an action as in-progress, as it is while another runner works on it.
     */
    protected function markRunning($id): void
    {
        global $wpdb;

        $now = gmdate('Y-m-d H:i:s');

        $updated = $wpdb->update(
            $wpdb->prefix . 'actionscheduler_actions',
            ['status' => 'in-progress', 'last_attempt_gmt' => $now, 'last_attempt_local' => $now],
            ['action_id' => $id]
        );

        $this->assertSame(1, $updated);
        $this->flushStore();
    }

    /**
     * Run the queue with postponed jobs set to wait before the next attempt.
     */
    protected function runQueueWithPostponeDelay(int $seconds): int
    {
        $delay = fn() => $seconds;
        add_filter('typerocket_job_postpone_delay', $delay);

        try {
            return Queue::run();
        } finally {
            remove_filter('typerocket_job_postpone_delay', $delay);
        }
    }

    protected function setQueueMode($mode): void
    {
        $config = Config::getFromContainer();
        $property = new \ReflectionProperty(Config::class, 'config');
        $values = $property->getValue($config);

        // Load config/queue.php before changing it.
        if (!isset($values['queue'])) {
            $config->locate('queue.jobs');
            $values = $property->getValue($config);
        }

        if ($mode === null) {
            unset($values['queue']['mode']);
        } else {
            $values['queue']['mode'] = $mode;
        }

        $property->setValue($config, $values);
    }

    /*
    |--------------------------------------------------------------------------
    | Dispatching
    |--------------------------------------------------------------------------
    */

    public function testDispatchSchedulesAPendingAction()
    {
        $before = time();
        $id = JobQueuePlainJob::dispatch(['name' => 'kim']);

        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);
        $this->assertSame('pending', $this->actionStatus($id));
        $this->assertSame([$id], $this->ids(JobQueuePlainJob::class, ['pending']));

        $action = \ActionScheduler::store()->fetch_action($id);

        $this->assertSame($this->hook(JobQueuePlainJob::class), $action->get_hook());
        $this->assertSame([['name' => 'kim']], $action->get_args());
        $this->assertGreaterThanOrEqual($before, $this->scheduledTime($id));
        $this->assertLessThanOrEqual(time(), $this->scheduledTime($id));
    }

    public function testDispatchUsesTheJobDelay()
    {
        $before = time();
        $id = JobQueueDelayedJob::dispatch();

        $this->assertGreaterThanOrEqual($before + JobQueueDelayedJob::DELAY, $this->scheduledTime($id));

        Queue::run();

        $this->assertSame('pending', $this->actionStatus($id));
        $this->assertSame(0, JobQueueRecorder::count('delayed.handle'));
    }

    public function testDispatchAtASetTime()
    {
        $time = time() + 7200;
        $id = JobQueuePlainJob::dispatch(['name' => 'kim'], $time);

        $this->assertSame($time, $this->scheduledTime($id));
    }

    public function testSameJobCanBeQueuedManyTimes()
    {
        $first = JobQueuePlainJob::dispatch(['name' => 'kim']);
        $second = JobQueuePlainJob::dispatch(['name' => 'kim']);

        $this->assertNotSame($first, $second);
        $this->assertCount(2, $this->ids(JobQueuePlainJob::class, ['pending']));
    }

    public function testUnregisteredJobCanNotBeQueued()
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('is not registered');

        JobQueueSyncJob::dispatch();
    }

    public function testSyncModeRunsTheJobRightAway()
    {
        $this->setQueueMode('sync');

        try {
            $result = JobQueueSyncJob::dispatch(['name' => 'kim']);
        } finally {
            $this->setQueueMode(null);
        }

        $this->assertSame(-1, $result);
        $this->assertSame([['name' => 'kim']], JobQueueRecorder::get('sync.handle'));
        $this->assertSame([], $this->ids(JobQueueSyncJob::class, ['pending', 'complete']));
    }

    /*
    |--------------------------------------------------------------------------
    | Running
    |--------------------------------------------------------------------------
    */

    public function testQueuedJobRunsOnceWithItsPayload()
    {
        $payload = [['name' => 'jim'], ['name' => 'kim']];
        $id = JobQueuePlainJob::dispatch($payload);

        Queue::run();

        $handled = JobQueueRecorder::get('plain.handle');

        $this->assertCount(1, $handled);
        $this->assertSame($payload, $handled[0]['payload']);
        $this->assertSame('complete', $this->actionStatus($id));
    }

    public function testRunningJobKnowsItsAction()
    {
        $id = JobQueuePlainJob::dispatch(['name' => 'kim']);

        Queue::run();

        $handled = JobQueueRecorder::get('plain.handle')[0];

        $this->assertEquals($id, $handled['id']);
        $this->assertInstanceOf(\ActionScheduler_Action::class, $handled['action']);
        $this->assertSame($this->hook(JobQueuePlainJob::class), $handled['action']->get_hook());
        $this->assertIsString($handled['context']);
    }

    public function testRunReturnsTheNumberOfActionsProcessed()
    {
        // Nothing else may be due, so clear the whole table as JobTest does.
        Queue::removeJobsAll();

        JobQueuePlainJob::dispatch(['n' => 1]);
        JobQueuePlainJob::dispatch(['n' => 2]);
        JobQueuePlainJob::dispatch(['n' => 3], time() + 3600);

        $this->assertSame(2, Queue::run());
        $this->assertSame(2, JobQueueRecorder::count('plain.handle'));
        $this->assertSame(0, Queue::run());
    }

    public function testJobRegisteredTwiceRunsOnce()
    {
        Queue::registerJob(JobQueueTwiceRegisteredJob::class);
        Queue::registerJob(JobQueueTwiceRegisteredJob::class);

        $id = JobQueueTwiceRegisteredJob::dispatch();

        Queue::run();

        $this->assertSame(1, JobQueueRecorder::count('twice.handle'));
        $this->assertSame('complete', $this->actionStatus($id));
    }

    public function testJobCanLogToItsAction()
    {
        $id = JobQueueLoggingJob::dispatch();

        Queue::run();

        $logId = JobQueueRecorder::get('logging.log_id')[0];

        $this->assertIsInt($logId);
        $this->assertGreaterThan(0, $logId);
        $this->assertContains('note from job', $this->logMessages($id));
    }

    public function testActionPropertiesAreReadOnly()
    {
        $job = new JobQueuePlainJob(['name' => 'kim']);

        $job->id = 5;
        $job->action = 'x';
        $job->context = 'x';
        $job->delay = 5;

        $this->assertNull($job->id);
        $this->assertNull($job->action);
        $this->assertNull($job->context);
        $this->assertNull($job->delay);
    }

    /*
    |--------------------------------------------------------------------------
    | Failing
    |--------------------------------------------------------------------------
    */

    public function testFailingJobIsMarkedFailedAndToldWhy()
    {
        $id = JobQueueFailingJob::dispatch(['name' => 'kim']);

        Queue::run();

        $failed = JobQueueRecorder::get('failing.failed');

        $this->assertCount(1, $failed);
        $this->assertSame('failed', $this->actionStatus($id));

        $data = $failed[0];

        $this->assertSame('job went wrong', $data['message']);
        $this->assertInstanceOf(\RuntimeException::class, $data['thrown']);
        $this->assertSame(['name' => 'kim'], $data['payload']);
        $this->assertSame(JobQueueFailingJob::class, $data['jobClass']);
        $this->assertEquals($id, $data['actionId']);
        $this->assertInstanceOf(\ActionScheduler_Action::class, $data['action']);
        $this->assertInstanceOf(JobQueueFailingJob::class, $data['job']);
        $this->assertArrayHasKey('file', $data);
        $this->assertArrayHasKey('context', $data);
        $this->assertContains('Error: job went wrong', $this->logMessages($id));
    }

    public function testFailingJobDoesNotStopOtherJobs()
    {
        $failing = JobQueueFailingJob::dispatch();
        $plain = JobQueuePlainJob::dispatch(['name' => 'kim']);

        Queue::run();

        $this->assertSame('failed', $this->actionStatus($failing));
        $this->assertSame('complete', $this->actionStatus($plain));
        $this->assertSame(1, JobQueueRecorder::count('plain.handle'));
    }

    public function testClassThatIsNotAJobFails()
    {
        $id = as_schedule_single_action(time(), $this->hook(JobQueueNotAJob::class), [['name' => 'kim']]);

        Queue::run();

        $this->assertSame('failed', $this->actionStatus($id));
        $this->assertNotEmpty(array_filter(
            $this->logMessages($id),
            fn($message) => str_contains($message, 'Job must be instance of')
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | AllowOneInSchedule
    |--------------------------------------------------------------------------
    */

    public function testAllowOneInScheduleBlocksASecondJob()
    {
        $first = JobQueueOneJob::dispatch(['name' => 'jim']);
        $error = null;

        try {
            JobQueueOneJob::dispatch(['name' => 'kim']);
        } catch (\Error $error) {
        }

        $this->assertInstanceOf(\Error::class, $error);
        $this->assertStringContainsString('can only be queued once at any given time', $error->getMessage());
        $this->assertEquals([$first], JobQueueRecorder::get('one.alreadyScheduled'));
        $this->assertSame([$first], $this->ids(JobQueueOneJob::class, ['pending']));
        $this->assertNotEmpty(array_filter(
            $this->logMessages($first),
            fn($message) => str_contains($message, 'can only be queued once')
        ));
    }

    public function testAllowOneInScheduleBlocksWhileTheFirstIsRunning()
    {
        $first = JobQueueOneJob::dispatch(['name' => 'jim']);
        $this->markRunning($first);

        $this->expectException(\Error::class);

        JobQueueOneJob::dispatch(['name' => 'kim']);
    }

    public function testAllowOneInScheduleAllowsAnotherAfterTheFirstIsDone()
    {
        $first = JobQueueOneJob::dispatch(['name' => 'jim']);

        Queue::run();

        $second = JobQueueOneJob::dispatch(['name' => 'kim']);

        Queue::run();

        $this->assertNotSame($first, $second);
        $this->assertSame('complete', $this->actionStatus($first));
        $this->assertSame('complete', $this->actionStatus($second));
        $this->assertSame([['name' => 'jim'], ['name' => 'kim']], JobQueueRecorder::get('one.handle'));
        $this->assertSame(0, JobQueueRecorder::count('one.alreadyScheduled'));
    }

    /*
    |--------------------------------------------------------------------------
    | WithoutOverlapping
    |--------------------------------------------------------------------------
    */

    public function testWithoutOverlappingRunsWhenNothingElseIsRunning()
    {
        $first = JobQueueNoOverlapJob::dispatch(['name' => 'jim']);
        $second = JobQueueNoOverlapJob::dispatch(['name' => 'kim']);

        Queue::run();

        $this->assertSame('complete', $this->actionStatus($first));
        $this->assertSame('complete', $this->actionStatus($second));
        $this->assertSame(2, JobQueueRecorder::count('nooverlap.handle'));
        $this->assertSame(0, JobQueueRecorder::count('nooverlap.postponed'));
    }

    public function testWithoutOverlappingWithADelayPostponesOnceWhileAnotherIsRunning()
    {
        $running = JobQueueNoOverlapJob::dispatch(['name' => 'jim']);
        $waiting = JobQueueNoOverlapJob::dispatch(['name' => 'kim']);
        $this->markRunning($running);

        $before = time();

        $ran = $this->runQueueWithPostponeDelay(MINUTE_IN_SECONDS);

        $postponed = JobQueueRecorder::get('nooverlap.postponed');
        $pending = $this->ids(JobQueueNoOverlapJob::class, ['pending']);

        // The job did not run. It was put back as one new action for later.
        $this->assertSame(1, $ran);
        $this->assertSame(0, JobQueueRecorder::count('nooverlap.handle'));
        $this->assertCount(1, $postponed);
        $this->assertEquals($pending, $postponed);
        $this->assertNotEquals($waiting, $postponed[0]);

        $new = \ActionScheduler::store()->fetch_action($postponed[0]);

        $this->assertSame([['name' => 'kim']], $new->get_args());
        $this->assertGreaterThanOrEqual($before + MINUTE_IN_SECONDS, $this->scheduledTime($postponed[0]));

        // The first attempt is closed and both actions say what happened.
        $this->assertSame('complete', $this->actionStatus($waiting));
        $this->assertSame('in-progress', $this->actionStatus($running));
        $this->assertNotEmpty(array_filter(
            $this->logMessages($waiting),
            fn($message) => str_contains($message, 'job postponed as a new action')
        ));
        $this->assertNotEmpty(array_filter(
            $this->logMessages($postponed[0]),
            fn($message) => str_contains($message, 'Created from postponed action')
        ));
    }

    public function testWithoutOverlappingPostponeDelayIsSetByFilter()
    {
        $running = JobQueueNoOverlapJob::dispatch(['name' => 'jim']);
        JobQueueNoOverlapJob::dispatch(['name' => 'kim']);
        $this->markRunning($running);

        $before = time();

        $this->runQueueWithPostponeDelay(600);

        $postponed = JobQueueRecorder::get('nooverlap.postponed');

        $this->assertCount(1, $postponed);
        $this->assertGreaterThanOrEqual($before + 600, $this->scheduledTime($postponed[0]));
    }

    public function testWithoutOverlappingRetriesRightAwayByDefault()
    {
        $running = JobQueueNoOverlapEndsOtherJob::dispatch(['name' => 'jim']);
        $waiting = JobQueueNoOverlapEndsOtherJob::dispatch(['name' => 'kim']);
        $this->markRunning($running);
        JobQueueNoOverlapEndsOtherJob::$running = $running;

        $before = time();

        Queue::run();

        $postponed = JobQueueRecorder::get('endsother.postponed');

        // Postponed once as a new action that was due at once, so the same
        // queue run picked it up again and ran it.
        $this->assertCount(1, $postponed);
        $this->assertNotEquals($waiting, $postponed[0]);
        $this->assertLessThanOrEqual($before, $this->scheduledTime($postponed[0]));
        $this->assertSame('complete', $this->actionStatus($waiting));
        $this->assertSame('complete', $this->actionStatus($postponed[0]));
        $this->assertSame([['name' => 'kim']], JobQueueRecorder::get('endsother.handle'));
    }

    public function testWithoutOverlappingPostponedJobRunsLater()
    {
        global $wpdb;

        $running = JobQueueNoOverlapJob::dispatch(['name' => 'jim']);
        JobQueueNoOverlapJob::dispatch(['name' => 'kim']);
        $this->markRunning($running);

        $this->runQueueWithPostponeDelay(MINUTE_IN_SECONDS);

        $postponed = JobQueueRecorder::get('nooverlap.postponed')[0];

        // The other job finishes and the postponed one comes due.
        \ActionScheduler::store()->delete_action($running);
        $past = gmdate('Y-m-d H:i:s', time() - 10);
        $wpdb->update(
            $wpdb->prefix . 'actionscheduler_actions',
            ['scheduled_date_gmt' => $past, 'scheduled_date_local' => $past],
            ['action_id' => $postponed]
        );
        $this->flushStore();

        Queue::run();

        $this->assertSame('complete', $this->actionStatus($postponed));
        $this->assertSame([['name' => 'kim']], JobQueueRecorder::get('nooverlap.handle'));
        $this->assertSame(1, JobQueueRecorder::count('nooverlap.postponed'));
    }

    public function testWithoutOverlappingRunsAnywayWhenItWillNotPostpone()
    {
        $running = JobQueueNoOverlapNoPostponeJob::dispatch(['name' => 'jim']);
        $waiting = JobQueueNoOverlapNoPostponeJob::dispatch(['name' => 'kim']);
        $this->markRunning($running);

        Queue::run();

        $this->assertSame([['name' => 'kim']], JobQueueRecorder::get('nopostpone.handle'));
        $this->assertSame(0, JobQueueRecorder::count('nopostpone.postponed'));
        $this->assertSame('complete', $this->actionStatus($waiting));
        $this->assertSame([], $this->ids(JobQueueNoOverlapNoPostponeJob::class, ['pending']));
    }

    public function testWithoutOverlappingIgnoresOtherJobClasses()
    {
        $other = JobQueueNoOverlapNoPostponeJob::dispatch(['name' => 'jim']);
        $this->markRunning($other);

        $id = JobQueueNoOverlapJob::dispatch(['name' => 'kim']);

        Queue::run();

        $this->assertSame('complete', $this->actionStatus($id));
        $this->assertSame(1, JobQueueRecorder::count('nooverlap.handle'));
        $this->assertSame(0, JobQueueRecorder::count('nooverlap.postponed'));
    }

    /*
    |--------------------------------------------------------------------------
    | Finding, canceling and removing
    |--------------------------------------------------------------------------
    */

    public function testFindScheduledJob()
    {
        $hook = $this->hook(JobQueuePlainJob::class);

        $this->assertEmpty(Queue::findScheduledJob($hook));

        $id = JobQueuePlainJob::dispatch(['name' => 'kim']);

        $this->assertEquals($id, Queue::findScheduledJob($hook));
        $this->assertEquals($id, Queue::findScheduledJob($hook, [['name' => 'kim']]));
        $this->assertEmpty(Queue::findScheduledJob($hook, [['name' => 'jim']]));
        $this->assertEmpty(Queue::findScheduledJob($this->hook(JobQueueOneJob::class)));

        $this->markRunning($id);

        $this->assertEquals($id, Queue::findScheduledJob($hook));

        Queue::cancelJobs(JobQueuePlainJob::class);
        $this->flushStore();

        $this->assertEquals($id, Queue::findScheduledJob($hook), 'A running job is not canceled.');
    }

    public function testFindScheduledJobSkipsFinishedJobs()
    {
        JobQueuePlainJob::dispatch(['name' => 'kim']);

        Queue::run();

        $this->assertEmpty(Queue::findScheduledJob($this->hook(JobQueuePlainJob::class)));
    }

    public function testCancelJobsCancelsOnlyThatJobClass()
    {
        $plain = JobQueuePlainJob::dispatch(['n' => 1], time() + 3600);
        $plainToo = JobQueuePlainJob::dispatch(['n' => 2], time() + 3600);
        $other = JobQueueLoggingJob::dispatch([], time() + 3600);

        Queue::cancelJobs(JobQueuePlainJob::class);

        $this->assertSame('canceled', $this->actionStatus($plain));
        $this->assertSame('canceled', $this->actionStatus($plainToo));
        $this->assertSame('pending', $this->actionStatus($other));

        Queue::run();

        $this->assertSame(0, JobQueueRecorder::count('plain.handle'));
    }

    /**
     * @return array{pending:int,complete:int,failed:int,canceled:int}
     */
    protected function makeOneActionOfEachStatus(): array
    {
        $complete = JobQueuePlainJob::dispatch(['n' => 1]);
        $failed = JobQueueFailingJob::dispatch();

        // Set up both statuses independently of the queue runner's request time budget.
        $runner = \ActionScheduler::runner();
        $runner->process_action($complete);
        $runner->process_action($failed);

        $canceled = JobQueueLoggingJob::dispatch([], time() + 3600);
        Queue::cancelJobs(JobQueueLoggingJob::class);

        $pending = JobQueuePlainJob::dispatch(['n' => 2], time() + 3600);

        $ids = compact('pending', 'complete', 'failed', 'canceled');

        foreach ($ids as $status => $id) {
            $this->assertSame($status, $this->actionStatus($id));
        }

        return $ids;
    }

    protected function assertRemoved(array $ids, array $removed): void
    {
        foreach ($ids as $status => $id) {
            $this->assertSame(
                !in_array($status, $removed),
                $this->actionExists($id),
                "Unexpected result for the {$status} action."
            );
        }
    }

    public function testRemoveJobsFailed()
    {
        $ids = $this->makeOneActionOfEachStatus();

        Queue::removeJobsFailed();

        $this->assertRemoved($ids, ['failed']);
    }

    public function testRemoveJobsCanceled()
    {
        $ids = $this->makeOneActionOfEachStatus();

        Queue::removeJobsCanceled();

        $this->assertRemoved($ids, ['canceled']);
    }

    public function testRemoveJobsCompleted()
    {
        $ids = $this->makeOneActionOfEachStatus();

        Queue::removeJobsCompleted();

        $this->assertRemoved($ids, ['complete']);
    }

    public function testRemoveJobsPending()
    {
        $ids = $this->makeOneActionOfEachStatus();

        Queue::removeJobsPending();

        $this->assertRemoved($ids, ['pending']);
    }

    public function testRemoveJobsByStatus()
    {
        $ids = $this->makeOneActionOfEachStatus();

        Queue::removeJobsByStatus(['failed', 'canceled']);

        $this->assertRemoved($ids, ['failed', 'canceled']);
    }

    public function testRemoveJobsAllKeepsRunningJobs()
    {
        $ids = $this->makeOneActionOfEachStatus();
        $running = JobQueuePlainJob::dispatch(['n' => 3]);
        $this->markRunning($running);

        Queue::removeJobsAll();

        $this->assertRemoved($ids, ['pending', 'complete', 'failed', 'canceled']);
        $this->assertTrue($this->actionExists($running));
    }

    /**
     * @return array{pending:int,complete:int,failed:int,canceled:int} actions that belong to another plugin
     */
    protected function makeOneOtherPluginActionOfEachStatus(): array
    {
        global $wpdb;

        $hook = 'jobqueuetest_other_plugin_hook';
        $ids = [];
        $now = gmdate('Y-m-d H:i:s');

        foreach (['pending', 'complete', 'failed', 'canceled'] as $status) {
            // The args mention the TypeRocket prefix on purpose: only the hook may decide.
            $id = as_schedule_single_action(time() + 3600, $hook, [Queue::HOOK_PREFIX . $status]);
            // A last attempt date keeps Action Scheduler's own cleanup from treating these as old.
            $wpdb->update(
                $wpdb->prefix . 'actionscheduler_actions',
                ['status' => $status, 'last_attempt_gmt' => $now, 'last_attempt_local' => $now],
                ['action_id' => $id]
            );
            $ids[$status] = $id;
        }

        $this->flushStore();

        return $ids;
    }

    protected function deleteActions(array $ids): void
    {
        foreach ($ids as $id) {
            if ($this->actionExists($id)) {
                \ActionScheduler::store()->delete_action($id);
            }
        }
    }

    public function testRemoveJobsRemovesAllPluginsActionsByDefault()
    {
        $ours = $this->makeOneActionOfEachStatus();
        $theirs = $this->makeOneOtherPluginActionOfEachStatus();

        try {
            Queue::removeJobsFailed();

            $this->assertRemoved($ours, ['failed']);
            $this->assertRemoved($theirs, ['failed']);

            Queue::removeJobsByStatus(['canceled']);

            $this->assertRemoved($ours, ['failed', 'canceled']);
            $this->assertRemoved($theirs, ['failed', 'canceled']);

            Queue::removeJobsAll();

            $this->assertRemoved($ours, ['pending', 'complete', 'failed', 'canceled']);
            $this->assertRemoved($theirs, ['pending', 'complete', 'failed', 'canceled']);
        } finally {
            $this->deleteActions($theirs);
        }
    }

    public function testRemoveJobsCanTargetTypeRocketJobsOnly()
    {
        $ours = $this->makeOneActionOfEachStatus();
        $theirs = $this->makeOneOtherPluginActionOfEachStatus();

        try {
            Queue::removeJobsFailed(true);

            $this->assertRemoved($ours, ['failed']);
            $this->assertRemoved($theirs, []);

            Queue::removeJobsCanceled(true);
            Queue::removeJobsCompleted(true);
            Queue::removeJobsPending(true);

            $this->assertRemoved($ours, ['pending', 'complete', 'failed', 'canceled']);
            $this->assertRemoved($theirs, []);

            $ours = $this->makeOneActionOfEachStatus();

            Queue::removeJobsByStatus(['failed', 'canceled'], true);

            $this->assertRemoved($ours, ['failed', 'canceled']);

            Queue::removeJobsAll(true);

            $this->assertRemoved($ours, ['pending', 'complete', 'failed', 'canceled']);
            $this->assertRemoved($theirs, []);
        } finally {
            $this->deleteActions($theirs);
        }
    }

    public function testTypeRocketOnlyRemovesJobsThatAreNoLongerRegistered()
    {
        $id = as_schedule_single_action(time() + 3600, Queue::HOOK_PREFIX . 'Utility\\JobQueueRetiredJob', [[]]);

        Queue::removeJobsPending(true);

        $this->assertFalse($this->actionExists($id));
    }

    /*
    |--------------------------------------------------------------------------
    | Action Scheduler settings from config/queue.php
    |--------------------------------------------------------------------------
    */

    public function testActionSchedulerPeriodsComeFromConfig()
    {
        $config = Config::get('queue.action_scheduler');

        $this->assertSame((int) $config['retention_period'], apply_filters('action_scheduler_retention_period', 1));
        $this->assertSame((int) $config['failure_period'], apply_filters('action_scheduler_failure_period', 1));
        $this->assertSame((int) $config['timeout_period'], apply_filters('action_scheduler_timeout_period', 1));
    }

    public function testFailedActionsAreKeptUnlessARetentionPeriodIsSet()
    {
        $period = Config::get('queue.action_scheduler.failed_retention_period');

        if (is_numeric($period)) {
            $this->assertTrue(apply_filters('action_scheduler_enable_failed_action_cleanup', true));
            $this->assertSame((int) $period, apply_filters('action_scheduler_retention_period_for_failed', 1));
        } else {
            $this->assertFalse(apply_filters('action_scheduler_enable_failed_action_cleanup', true));
            $this->assertSame(1, apply_filters('action_scheduler_retention_period_for_failed', 1));
        }
    }
}
