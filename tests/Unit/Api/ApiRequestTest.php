<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Admin\Config;
use ThreadSafe\Admin\Kernel;
use ThreadSafe\Api\ApiClient;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiEndpoint;
use ThreadSafe\Api\ApiJob;
use ThreadSafe\Api\ApiJobStore;
use ThreadSafe\Api\ApiQueue;
use ThreadSafe\App\BackupService;
use ThreadSafe\App\TriggerService;
use ThreadSafe\App\WorkerLauncher;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Plugin\PluginRegistry;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Web\AgentSignature;
use ThreadSafe\Web\Request;
use ThreadSafe\Web\Response;

/**
 * `request` and `status` through the kernel, with real backups made a tick at a time, and the queue worked off by the command of the trigger.
 */
final class ApiRequestTest extends TestCase
{
    use TempDirectory;

    private BackupFixture $fixture;

    private ApiClient $client;

    /** Near the real time: the record of a run holds the real one. */
    private int $now;

    protected function setUp(): void
    {
        $this->now = time();
        $this->fixture = new BackupFixture($this->tempDirectory());
        $this->client = (new ApiClientStore($this->fixture->data . '/api-clients.json'))->add('threadcare', ['blog'], '');
        Config::defaults()->with('cron.mode', 'ticks')->save($this->fixture->data . '/config.json');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>}
     */
    private function call(string $uri, ?array $body = null, ?ApiClient $client = null): array
    {
        $client ??= $this->client;
        $method = $body === null ? 'GET' : 'POST';
        $text = $body === null ? '' : (string) json_encode($body);
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $query = str_contains($uri, '?job=') ? ['job' => substr($uri, strpos($uri, '?job=') + 5)] : [];
        $headers = [ApiEndpoint::HEADER_CLIENT => $client->name] + AgentSignature::headers($client->secret, $method, $uri, $text, $this->now);
        $kernel = new Kernel($this->fixture->data, '', fn (): int => $this->now, static fn (): Budget => new Budget(0.0));
        $response = $kernel->handle(new Request(
            method: $method,
            query: $query,
            https: true,
            path: $path,
            headers: array_change_key_case($headers),
            uri: $uri,
            body: $text,
        ));
        $data = json_decode($response->body, true);
        self::assertIsArray($data, $response->body);

        return [$response->status, $data];
    }

    /** @return array<string, mixed> */
    private function ask(string $requestId = 'r1', ?int $maxAge = null): array
    {
        [$status, $job] = $this->call('/api/request', ['profile' => 'blog', 'requestId' => $requestId, 'reason' => "before update:\nakismet"] + ($maxAge === null ? [] : ['maxAge' => $maxAge]));
        self::assertSame(200, $status, (string) json_encode($job));

        return $job;
    }

    /**
     * Asks until the job has ended.
     *
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    private function follow(array $job): array
    {
        for ($i = 0; $i < 200 && in_array($job['state'], ['queued', 'running'], true); $i++) {
            $this->now += 1;
            [$status, $job] = $this->call('/api/status?job=' . $job['job']);
            self::assertSame(200, $status);
        }

        return $job;
    }

    public function testARequestedBackupIsMadeByTheQuestionsAboutIt(): void
    {
        $queued = $this->ask();
        self::assertSame(['queued', 'blog', 'r1'], [$queued['state'], $queued['profile'], $queued['requestId']]);
        self::assertSame($queued['job'], $this->ask()['job'], 'the same request id queues once');

        [, $first] = $this->call('/api/status?job=' . $queued['job']);
        self::assertSame('running', $first['state']);
        [$status, $refused] = $this->call('/api/request', ['profile' => 'blog', 'requestId' => 'r2']);
        self::assertSame([409, 'open-request'], [$status, $refused['error']]);

        $done = $this->follow($first);
        self::assertSame('done', $done['state'], (string) json_encode($done));
        self::assertContains($done['backup']['status'], ['ok', 'ok-with-warnings', 'unverified']);
        self::assertFalse($done['backup']['encrypted']);
        self::assertGreaterThan(0, $done['backup']['size']);
        self::assertSame('profiles/blog/backups/' . $done['backup']['name'], $done['backup']['page']);
        self::assertFileExists($this->fixture->storageDirectory . '/' . $done['backup']['name'] . '.json');
        self::assertSame([], $this->fixture->runs->all('backup'), 'the record of the run is gone');
        $audit = (string) file_get_contents($this->fixture->data . '/audit.log');
        self::assertStringContainsString('"reason":"before update: akismet"', $audit);
        self::assertStringContainsString('"source":"request"', $audit);
    }

    public function testAQueuedJobOfAProfileThatTheClientLostDoesNotStart(): void
    {
        $queued = $this->ask();
        (new ApiClientStore($this->fixture->data . '/api-clients.json'))->changeProfiles('threadcare', ['wiki']);

        TriggerService::create($this->fixture->data)->work(static function (): void {
        });

        $job = (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->all()[$queued['job']];
        self::assertSame([ApiJob::FAILED, 'unknown-profile'], [$job->state, $job->error]);
        self::assertSame([], $this->fixture->runs->all('backup'));
    }

    public function testOneBackupAnHourAndAYoungOneIsAnswered(): void
    {
        $done = $this->follow($this->ask());

        [$status, $refused] = $this->call('/api/request', ['profile' => 'blog', 'requestId' => 'r2']);
        self::assertSame([429, 'too-soon'], [$status, $refused['error']]);
        self::assertGreaterThan(3500, $refused['retryAfter']);

        $answered = $this->ask('r3', maxAge: 3600);
        self::assertSame(['done', $done['backup']['name']], [$answered['state'], $answered['backup']['name']]);
        self::assertNotSame($done['job'], $answered['job']);

        $this->now += ApiQueue::PAUSE;
        self::assertSame('queued', $this->ask('r4', maxAge: 60)['state'], 'older than asked for: a new one is made, and the hour is over');
    }

    public function testAnswersWithAYoungBackupTakeALimitedPlaceInTheListOfJobs(): void
    {
        $made = $this->follow($this->ask());
        for ($i = 0; $i < ApiQueue::KEEP_UNMADE + 15; ++$i) {
            $last = $this->ask('young' . $i, maxAge: 3600);
            self::assertSame('done', $last['state']);
        }

        $jobs = (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->all();
        self::assertCount(ApiQueue::KEEP_UNMADE + 1, $jobs);
        self::assertArrayHasKey($made['job'], $jobs, 'the job that made the backup stays');
        self::assertArrayHasKey($last['job'], $jobs, 'and so does the newest answer');
    }

    public function testOnlyACallThatChangesAHoldIsWrittenToTheAuditLog(): void
    {
        $backup = $this->follow($this->ask())['backup']['name'];
        $log = fn (string $event): int => substr_count((string) @file_get_contents($this->fixture->data . '/audit.log'), '"event":"' . $event . '"');
        $call = function (string $which, string $name): void {
            self::assertSame(200, $this->call('/api/' . $which, ['profile' => 'blog', 'backup' => $name])[0]);
        };

        for ($i = 0; $i < 5; ++$i) {
            $call('release', 'blog_none-' . $i);
            $call('release', $backup);
        }
        self::assertSame(0, $log('api.released'), 'nothing was held');

        $call('hold', $backup);
        $call('hold', $backup);
        self::assertSame(1, $log('api.held'));

        $call('release', $backup);
        $call('release', $backup);
        self::assertSame(1, $log('api.released'));
    }

    public function testARepeatedRequestTakesALimitedPlaceInTheAuditLog(): void
    {
        for ($i = 0; $i < 45; ++$i) {
            self::assertSame('queued', $this->ask('same')['state']);
        }

        $log = (string) file_get_contents($this->fixture->data . '/audit.log');
        self::assertSame(30, substr_count($log, '"event":"api.requested"'));
        self::assertSame(1, substr_count($log, '"event":"audit.limited"'));
    }

    public function testAFailedBackupDoesNotUseUpTheHour(): void
    {
        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => 'blog', 'type' => 'generic', 'path' => $this->fixture->site . '-gone', 'storage' => $this->fixture->storageDirectory]));

        $log = (string) ini_set('error_log', $this->tempDirectory() . '/php.log');
        try {
            $failed = $this->follow($this->ask());
        } finally {
            ini_set('error_log', $log);
        }

        self::assertSame(['failed', 'failed'], [$failed['state'], $failed['error']], (string) json_encode($failed));
        self::assertSame('queued', $this->ask('r2')['state']);
    }

    public function testTheCommandOfTheTriggerWorksOffTheQueue(): void
    {
        $queued = $this->ask();

        $lines = [];
        $exit = TriggerService::create($this->fixture->data, fn (): int => $this->now)->work(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(0, $exit, implode("\n", $lines));
        [, $done] = $this->call('/api/status?job=' . $queued['job']);
        self::assertSame('done', $done['state'], implode("\n", $lines));
    }

    public function testAScheduleThatIsDueGoesBeforeARequest(): void
    {
        Config::defaults()->with('cron.mode', 'ticks')->with('schedule.timezone', 'UTC')->save($this->fixture->data . '/config.json');
        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => 'blog', 'type' => 'generic', 'path' => $this->fixture->site,
            'storage' => $this->fixture->storageDirectory, 'schedule' => ['every' => 'day', 'at' => gmdate('H:i', $this->now + 120)]]));
        TriggerService::create($this->fixture->data, fn (): int => $this->now)->call(); // the schedule is seen before it is due
        $this->now += 300;
        $queued = $this->ask();

        [, $first] = $this->call('/api/status?job=' . $queued['job']);

        self::assertSame('queued', $first['state'], 'the call worked on the backup of the schedule');
        $done = $this->follow($first);
        self::assertSame('done', $done['state'], (string) json_encode($done));
        self::assertStringContainsString('"source":"schedule"', (string) file_get_contents($this->fixture->data . '/audit.log'));
    }

    public function testAJobBelongsToItsClient(): void
    {
        $queued = $this->ask();
        $other = (new ApiClientStore($this->fixture->data . '/api-clients.json'))->add('other', ['blog'], '');

        [$status, $answer] = $this->call('/api/status?job=' . $queued['job'], client: $other);

        self::assertSame([404, 'unknown-job'], [$status, $answer['error']]);
    }

    public function testWhatIsNotAcceptedSaysWhy(): void
    {
        [$status, $answer] = $this->call('/api/request', ['profile' => 'shop', 'requestId' => 'r1']);
        self::assertSame([404, 'unknown-profile'], [$status, $answer['error']]);
        foreach ([[], ['profile' => 'blog'], ['profile' => 'blog', 'requestId' => 'a b'], ['profile' => 'blog', 'requestId' => 'r', 'maxAge' => '5']] as $body) {
            [$status, $answer] = $this->call('/api/request', $body);
            self::assertSame([400, 'bad-request'], [$status, $answer['error']]);
        }
    }

    /** A process that was killed between taking a job and noting its run leaves the job "running" with no run. */
    public function testAJobThatWasTakenButNeverStartedIsQueuedAgain(): void
    {
        $queued = $this->ask();
        $this->takeWithoutNotingTheRun($queued['job']);

        $this->now += 60;
        [, $young] = $this->call('/api/status?job=' . $queued['job']);
        self::assertSame('running', $young['state'], 'it may still be starting');

        $this->now += 300;
        [, $again] = $this->call('/api/status?job=' . $queued['job']);
        $done = $this->follow($again);

        self::assertSame('done', $done['state'], (string) json_encode($done));
        self::assertCount(1, glob($this->fixture->storageDirectory . '/*.zip') ?: []);
    }

    public function testAJobWhoseRunWasMadeButNotNotedGetsThatRun(): void
    {
        $queued = $this->ask();
        $this->takeWithoutNotingTheRun($queued['job']);
        $run = $this->backupService()->startRequested('blog', snapshot: false);

        $this->now += 360;
        [, $answer] = $this->call('/api/status?job=' . $queued['job']);
        self::assertSame($run->id, (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->all()[$queued['job']]->run);
        $done = $this->follow($answer);

        self::assertSame('done', $done['state'], (string) json_encode($done));
        self::assertCount(1, glob($this->fixture->storageDirectory . '/*.zip') ?: []);
    }

    public function testAJobWhoseRunEndedWithoutBeingNotedGetsItsBackup(): void
    {
        $queued = $this->ask();
        $this->takeWithoutNotingTheRun($queued['job']);
        $service = $this->backupService();
        $service->complete($service->startRequested('blog', snapshot: true)->id);   // as the trigger does with an interrupted run

        $this->now += 360;
        [, $answer] = $this->call('/api/status?job=' . $queued['job']);
        $done = $this->follow($answer);

        self::assertSame('done', $done['state'], (string) json_encode($done));
        self::assertCount(1, glob($this->fixture->storageDirectory . '/*.zip') ?: [], 'no second backup');
    }

    private function backupService(): BackupService
    {
        return new BackupService($this->fixture->profiles, PluginRegistry::load(), $this->fixture->runs, $this->fixture->data, static fn (): Budget => Budget::unlimited(), fn (): int => $this->now, 60);
    }

    private function takeWithoutNotingTheRun(string $id): void
    {
        $now = $this->now;
        (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->change(static function (array &$jobs) use ($id, $now): void {
            $jobs[$id] = $jobs[$id]->with(['state' => ApiJob::RUNNING, 'started' => $now]);
        });
    }

    /** A worker that the API starts is told so: it must not look like something that calls the trigger. */
    public function testAWorkerStartedByAQuestionIsMarkedAsRequestedEvenForADueSchedule(): void
    {
        $commands = [];
        $trigger = $this->workerTrigger($commands);
        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => 'blog', 'type' => 'generic', 'path' => $this->fixture->site,
            'storage' => $this->fixture->storageDirectory, 'schedule' => ['every' => 'day', 'at' => gmdate('H:i', $this->now + 120)]]));
        $trigger()->drive(); // the schedule is seen before it is due
        $this->now += 300;

        $trigger()->drive();

        self::assertCount(1, $commands);
        self::assertStringContainsString(WorkerLauncher::REQUESTED . '=1', $commands[0]);
    }

    public function testAWorkerStartedByTheAddressIsNotMarkedAsRequestedEvenWithAWaitingRequest(): void
    {
        $commands = [];
        $trigger = $this->workerTrigger($commands);
        $this->ask();
        $this->now += 31; // a worker may be started again

        $trigger()->call();

        self::assertCount(1, $commands);
        self::assertStringNotContainsString(WorkerLauncher::REQUESTED, $commands[0]);
    }

    /**
     * @param list<string> $commands
     *
     * @return \Closure(): TriggerService
     */
    private function workerTrigger(array &$commands): \Closure
    {
        Config::defaults()->with('schedule.timezone', 'UTC')->save($this->fixture->data . '/config.json');

        return function () use (&$commands): TriggerService {
            $clock = fn (): int => $this->now;

            return TriggerService::create($this->fixture->data, $clock, null, new WorkerLauncher($this->fixture->data, '/usr/bin/php8.4', static function (string $command) use (&$commands): bool {
                $commands[] = $command;

                return true;
            }, $clock));
        };
    }

    public function testARequestThatNobodyAsksAboutIsDropped(): void
    {
        $queued = $this->ask();

        $this->now += ApiQueue::DROP_AFTER + 1;
        [, $answer] = $this->call('/api/status?job=' . $queued['job']);

        self::assertSame(['failed', 'not-started'], [$answer['state'], $answer['error']]);
    }

    public function testTheGuideNamesEveryCodeOfAFailedJob(): void
    {
        $root = dirname(__DIR__, 3);
        $queue = (string) file_get_contents($root . '/src/Api/ApiQueue.php');
        preg_match_all('~(?:->fail\(\$job->id, |->drop\(\$job, \$run, |\$usable \? \'\' : )\'([a-z-]+)\'~', $queue, $codes);
        preg_match('~^`failed` has the codes .*$~m', (string) file_get_contents($root . '/docs/API.md'), $line);

        self::assertGreaterThanOrEqual(6, count(array_unique($codes[1])), 'the codes were found in the source');
        foreach (array_unique($codes[1]) as $code) {
            self::assertStringContainsString("`$code`", $line[0] ?? '', $code);
        }
    }

    public function testAnInactiveProfileTakesNoRequestAndAQueuedOneDoesNotStart(): void
    {
        $queued = $this->ask();
        $this->fixture->profiles->save($this->fixture->profiles->load('blog')->with(['inactive' => true]));

        $job = $this->follow($queued);
        self::assertSame(['failed', 'inactive-profile'], [$job['state'], $job['error'] ?? null], (string) json_encode($job));
        [$status, $refused] = $this->call('/api/request', ['profile' => 'blog', 'requestId' => 'r2']);
        self::assertSame([409, 'inactive-profile'], [$status, $refused['error']]);
    }
}
