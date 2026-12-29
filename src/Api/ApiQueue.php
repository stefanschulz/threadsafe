<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use Closure;
use DateTimeZone;
use LogicException;
use Throwable;
use ThreadSafe\App\BackupService;
use ThreadSafe\Core\Exception\GuardFailed;
use ThreadSafe\Engine\EngineException;
use ThreadSafe\Engine\Run;
use ThreadSafe\Engine\RunStatus;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Storage\BackupEntry;
use ThreadSafe\Storage\LocalStorage;

/**
 * The requested backups (docs/PHASE19.md 3.2, 3.3). This class accepts and follows jobs; the work is done by {@see \ThreadSafe\App\TriggerService},
 * after the schedules that are due, as a worker or a tick at a time.
 */
final class ApiQueue
{
    /** Between two backups that were made on request, per profile (seconds). */
    public const int PAUSE = 3600;

    /** A job that nobody asked about, or that did not start, within this is dropped. */
    public const int DROP_AFTER = 86400;

    /** How long a job may be "running" without a run before it is taken to have been left behind. */
    private const int START_GRACE = 300;

    /** The statuses that end a job as done (decision 9). */
    public const array USABLE = ['ok', 'ok-with-warnings', 'unverified'];

    /** How long an ended job is kept: a client may still ask about it, and hold its backup. */
    private const int KEEP = 30 * 86400;

    /** How many ended jobs for which nothing was made are kept per client and profile; the ones asked about least recently go first. */
    public const int KEEP_UNMADE = 100;

    private readonly ApiJobStore $jobs;

    /**
     * @param Closure(): int $clock
     */
    public function __construct(private readonly string $data, private readonly ProfileStore $profiles, private readonly BackupService $backups, private readonly Closure $clock)
    {
        $this->jobs = new ApiJobStore($data . '/api-jobs.json');
    }

    /**
     * @param int|null $maxAge a usable backup that began at most this many seconds ago is the answer, and nothing is made
     *
     * @throws ApiRefusal
     * @throws ApiException
     */
    public function request(ApiClient $client, string $profile, string $requestId, string $reason, ?int $maxAge): ApiJob
    {
        if (!$client->mayAccess($profile) || !$this->profiles->exists($profile)) {
            throw new ApiRefusal('unknown-profile', 'This client has no such profile.', 404);
        }
        $inactive = $this->profiles->load($profile)->inactive;
        $this->tidy();
        $now = ($this->clock)();
        $young = $maxAge === null ? null : $this->newestUsable($profile, $now - $maxAge);

        return $this->jobs->change(function (array &$jobs) use ($client, $profile, $requestId, $reason, $young, $now, $inactive): ApiJob {
            foreach ($jobs as $job) {
                if ($job->client === $client->name && $job->requestId === $requestId) {
                    if ($job->profile !== $profile) {
                        throw new ApiRefusal('bad-request', 'This request id was used for another profile.', 400);
                    }

                    return $jobs[$job->id] = $job->with(['seen' => $now]);
                }
            }
            if ($inactive) {
                throw new ApiRefusal('inactive-profile', 'This profile is inactive: no backup is made of it until it is switched on again.', 409);
            }
            $id = bin2hex(random_bytes(12));
            $new = new ApiJob($id, $client->name, $profile, $requestId, $reason, ApiJob::QUEUED, $now, $now);
            if ($young !== null) {
                self::makeRoom($jobs, $client->name, $profile);

                return $jobs[$id] = $new->with(['state' => ApiJob::DONE, 'backup' => $young]);
            }
            $wait = 0;
            foreach ($jobs as $other) {
                if ($other->profile !== $profile) {
                    continue;
                }
                if ($other->isOpen()) {
                    throw new ApiRefusal('open-request', 'There is a request for this profile that has not ended.', 409);
                }
                if ($other->made) {
                    $wait = max($wait, $other->started + self::PAUSE - $now);
                }
            }
            if ($wait > 0) {
                throw new ApiRefusal('too-soon', 'A backup of this profile was made on request less than an hour ago.', 429, $wait);
            }

            return $jobs[$id] = $new;
        });
    }

    /**
     * Forgets ended jobs without a backup of their own so that one more fits under {@see KEEP_UNMADE}: such a job costs a call and nothing else.
     *
     * @param array<string, ApiJob> $jobs
     */
    private static function makeRoom(array &$jobs, string $client, string $profile): void
    {
        $ended = array_filter($jobs, static fn (ApiJob $job): bool => $job->client === $client && $job->profile === $profile && !$job->isOpen() && !$job->made);
        uasort($ended, static fn (ApiJob $a, ApiJob $b): int => max($a->seen, $a->created) <=> max($b->seen, $b->created));
        foreach (array_slice(array_keys($ended), 0, max(0, count($ended) - self::KEEP_UNMADE + 1)) as $id) {
            unset($jobs[$id]);
        }
    }

    /**
     * A job of this client, noted as asked about.
     *
     * @throws ApiRefusal
     * @throws ApiException
     */
    public function ask(ApiClient $client, string $id): ApiJob
    {
        $this->tidy();
        $now = ($this->clock)();

        return $this->jobs->change(static function (array &$jobs) use ($client, $id, $now): ApiJob {
            $job = $jobs[$id] ?? null;
            if ($job === null || $job->client !== $client->name || !$client->mayAccess($job->profile)) {
                throw new ApiRefusal('unknown-job', 'There is no such job.', 404);
            }

            return $jobs[$id] = $job->with(['seen' => $now]);
        });
    }

    /** The oldest job that waits to be started. */
    public function nextQueued(): ?ApiJob
    {
        $this->tidy();
        foreach ($this->jobs->all() as $job) {
            if ($job->state === ApiJob::QUEUED) {
                return $job;
            }
        }

        return null;
    }

    /** The run of a job that is going. */
    public function runningRun(): ?Run
    {
        foreach ($this->jobs->all() as $job) {
            if ($job->state !== ApiJob::RUNNING || $job->run === '') {
                continue;
            }
            try {
                $run = $this->backups->find($job->run);
            } catch (EngineException) {
                continue;
            }
            if ($run->status === RunStatus::Running) {
                return $run;
            }
        }

        return null;
    }

    public function owns(string $runId): bool
    {
        foreach ($this->jobs->all() as $job) {
            if ($job->run === $runId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Starts the run of a queued job.
     *
     * @param bool $snapshot true in a command line process, which works on the run to its end
     *
     * @return Run|null null: the job was taken by someone else, or has failed
     *
     * @throws GuardFailed another backup is active; the job waits
     */
    public function start(ApiJob $job, bool $snapshot): ?Run
    {
        if (!$this->profiles->exists($job->profile)) {
            $this->fail($job->id, 'unknown-profile', 'The profile does not exist any more.');

            return null;
        }
        if ($this->profiles->load($job->profile)->inactive) {
            $this->fail($job->id, 'inactive-profile', 'The profile was made inactive before the backup began.');

            return null;
        }
        $client = (new ApiClientStore($this->data . '/api-clients.json'))->find($job->client);
        if ($client !== null && !$client->mayAccess($job->profile)) {
            $this->fail($job->id, 'unknown-profile', 'The client has no such profile any more.');

            return null;
        }
        $this->backups->assertNoActiveRun();
        $now = ($this->clock)();
        // the job is taken before the run is made, so that two processes cannot both start it
        $taken = $this->jobs->change(static function (array &$jobs) use ($job, $now): bool {
            $current = $jobs[$job->id] ?? null;
            if ($current === null || $current->state !== ApiJob::QUEUED) {
                return false;
            }
            $jobs[$job->id] = $current->with(['state' => ApiJob::RUNNING, 'started' => $now]);

            return true;
        });
        if (!$taken) {
            return null;
        }
        try {
            $run = $this->backups->startRequested($job->profile, $snapshot);
        } catch (GuardFailed $e) {
            $this->update($job->id, ['state' => ApiJob::QUEUED, 'started' => 0]);

            throw $e;
        } catch (Throwable $e) {
            $this->fail($job->id, 'failed', 'The backup could not be started; the error log of the host says why.');

            throw $e;
        }
        $this->update($job->id, ['run' => $run->id]);

        return $run;
    }

    /**
     * A run ended with a backup: the job of it, if there is one, learns it.
     *
     * @param array<string, mixed> $result the result of the run
     */
    public function succeeded(string $runId, array $result): void
    {
        foreach ($this->jobs->all() as $job) {
            if ($job->run === $runId && $job->isOpen()) {
                $this->finish($job, is_string($result['backup'] ?? null) ? $this->describe($job->profile, $result['backup']) : null);
            }
        }
    }

    /** A run failed: the job of it, if there is one, learns it. */
    public function failed(string $runId): void
    {
        foreach ($this->jobs->all() as $job) {
            if ($job->run === $runId && $job->isOpen()) {
                $this->fail($job->id, 'failed', 'The backup failed; the audit log and the error log of the host say why.');
            }
        }
    }

    /**
     * Brings the jobs up to date with what happened without them: a run that was ended or given up in the web interface, a client that was
     * removed, a job that was dropped. Old ended jobs are forgotten.
     *
     * @throws ApiException
     */
    public function tidy(): void
    {
        $now = ($this->clock)();
        $clients = new ApiClientStore($this->data . '/api-clients.json');
        foreach ($this->jobs->all() as $job) {
            if (!$job->isOpen()) {
                continue;
            }
            if ($job->state === ApiJob::RUNNING && $job->run === '' && $now - $job->started > self::START_GRACE) {
                $this->recover($job);
                continue;
            }
            $run = null;
            if ($job->run !== '') {
                try {
                    $run = $this->backups->find($job->run);
                } catch (EngineException) {
                    // the record is gone: the storage tells what became of the run
                    $this->finish($job, $this->madeAt($job->profile, $job->started));
                    continue;
                }
            }
            if ($run !== null && $run->status === RunStatus::Finished) {
                $result = $this->backups->result($run);
                $name = $result['backup'] ?? null;
                $this->finish($job, is_string($name) ? $this->describe($job->profile, $name) : null);
            } elseif ($run !== null && $run->status === RunStatus::Failed) {
                $this->fail($job->id, 'failed', 'The backup failed; the audit log and the error log of the host say why.');
            } elseif ($clients->find($job->client) === null) {
                $this->drop($job, $run, 'client-removed', 'The client was removed.');
            } elseif ($job->state === ApiJob::QUEUED && $now - $job->created > self::DROP_AFTER) {
                $this->drop($job, $run, 'not-started', 'The backup did not start within a day.');
            } elseif ($now - $job->seen > self::DROP_AFTER) {
                $this->drop($job, $run, 'dropped', 'Nobody asked about this request for a day.');
            }
        }
        if (is_file($this->data . '/api-jobs.json')) {
            $this->jobs->change(static function (array &$jobs) use ($now): void {
                $jobs = array_filter($jobs, static fn (ApiJob $job): bool => $job->isOpen() || $now - max($job->seen, $job->created) <= self::KEEP);
            });
        }
    }

    /**
     * A job that is "running" without a run: the process that took it was ended before it noted the run. What it did is looked up: a run
     * that was made (noted now), a backup that such a run already made (the job is done), or nothing (the job is queued again).
     */
    private function recover(ApiJob $job): void
    {
        foreach ($this->backups->runs() as $run) {
            if (($run->state['source'] ?? null) === 'request' && ($run->state['profileId'] ?? null) === $job->profile
                && $run->created >= $job->started - 1 && !$this->owns($run->id)) {
                $this->update($job->id, ['run' => $run->id]);

                return;
            }
        }
        foreach ($this->entries($job->profile) as $entry) {
            if ($entry->condition === BackupEntry::COMPLETE && $entry->sidecar?->source === 'request' && $entry->name->time->getTimestamp() >= $job->started - 1) {
                $this->finish($job, self::facts($entry));

                return;
            }
        }
        $this->update($job->id, ['state' => ApiJob::QUEUED, 'started' => 0]);
    }

    private function drop(ApiJob $job, ?Run $run, string $error, string $message): void
    {
        if ($run !== null) {
            try {
                $this->backups->abandon($run->id);
            } catch (GuardFailed) {
                return; // being worked on: it ends by itself
            }
        }
        $this->fail($job->id, $error, $message);
    }

    /** @param array<string, mixed>|null $backup */
    private function finish(ApiJob $job, ?array $backup): void
    {
        if ($backup === null) {
            $this->fail($job->id, 'failed', 'The run ended without a backup.');

            return;
        }
        $usable = in_array($backup['status'] ?? '', self::USABLE, true);
        $this->update($job->id, ['state' => $usable ? ApiJob::DONE : ApiJob::FAILED, 'backup' => $backup, 'made' => true,
            'error' => $usable ? '' : 'faulty', 'message' => $usable ? '' : 'The backup was written, but its check found it faulty.']);
    }

    private function fail(string $id, string $error, string $message): void
    {
        $this->update($id, ['state' => ApiJob::FAILED, 'error' => $error, 'message' => $message]);
    }

    /**
     * Changes a job that has not ended; an ended one stays as it is.
     *
     * @param array<string, mixed> $changes
     */
    private function update(string $id, array $changes): void
    {
        $this->jobs->change(static function (array &$jobs) use ($id, $changes): void {
            $job = $jobs[$id] ?? null;
            if ($job !== null && $job->isOpen()) {
                $jobs[$id] = $job->with($changes);
            }
        });
    }

    /** @return array<string, mixed>|null the newest usable backup of the profile that began at $since or later */
    private function newestUsable(string $profile, int $since): ?array
    {
        foreach ($this->entries($profile) as $entry) {
            if ($entry->condition === BackupEntry::COMPLETE && $entry->sidecar !== null && in_array($entry->label(), self::USABLE, true) && $entry->name->time->getTimestamp() >= $since) {
                return self::facts($entry);
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null the backup that a run which began at $started made */
    private function madeAt(string $profile, int $started): ?array
    {
        foreach ($this->entries($profile) as $entry) {
            if ($entry->condition === BackupEntry::COMPLETE && $entry->sidecar !== null && abs($entry->name->time->getTimestamp() - $started) <= 60) {
                return self::facts($entry);
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function describe(string $profile, string $name): ?array
    {
        foreach ($this->entries($profile) as $entry) {
            if ($entry->name->base() === $name && $entry->sidecar !== null) {
                return self::facts($entry);
            }
        }

        return null;
    }

    /** @return list<BackupEntry> newest first */
    private function entries(string $profile): array
    {
        try {
            return (new BackupCatalog(new LocalStorage($this->profiles->load($profile)->storage)))->entries($profile, false);
        } catch (Throwable $e) {
            @error_log('ThreadSafe API: ' . $e->getMessage());

            return [];
        }
    }

    /** @return array<string, mixed> */
    private static function facts(BackupEntry $entry): array
    {
        $sidecar = $entry->sidecar ?? throw new LogicException('A backup without its sidecar file.');

        return [
            'name' => $entry->name->base(),
            'time' => $entry->name->time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'size' => $sidecar->size(),
            'status' => $entry->label(),
            'warnings' => count($sidecar->manifest->warnings),
            'encrypted' => $sidecar->encryption !== null,
        ];
    }
}
