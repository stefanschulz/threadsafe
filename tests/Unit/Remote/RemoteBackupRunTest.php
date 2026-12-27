<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Remote;

use PHPUnit\Framework\TestCase;
use ThreadSafe\App\BackupService;
use ThreadSafe\App\CatalogService;
use ThreadSafe\Backup\BackupName;
use ThreadSafe\Backup\BackupState;
use ThreadSafe\Core\Exception\GuardFailed;
use ThreadSafe\Core\Exception\StepFailed;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Engine\Run;
use ThreadSafe\Engine\RunStatus;
use ThreadSafe\Plugin\PluginRegistry;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\RemoteSettings;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Remote\AgentClient;
use ThreadSafe\Remote\AgentResponse;
use ThreadSafe\Remote\RemoteBackupRun;
use ThreadSafe\Tests\Support\AgentHost;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * The backup of a remote profile (docs/PHASE13.md 3.3), as the app runs it: through {@see BackupService}, against an agent in the same process. The site is made,
 * fetched with Range, checked, put into the storage, told about, and listed by the catalog like any other backup.
 */
final class RemoteBackupRunTest extends TestCase
{
    use TempDirectory;

    private AgentHost $host;

    private string $central;

    private string $storage;

    private ProfileStore $profiles;

    /** The budget of a tick: unlimited, or small, or none at all. */
    private Budget $budget;

    protected function setUp(): void
    {
        $base = $this->tempDirectory();
        $this->host = new AgentHost($base);
        $this->central = $base . '/central';
        $this->storage = $this->central . '/storage';
        mkdir($this->central . '/data/profiles', 0777, true);
        mkdir($this->storage, 0777, true);
        $this->profiles = new ProfileStore($this->central . '/data/profiles');
        $this->profiles->save($this->profile('shop'));
        $this->budget = Budget::unlimited();
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function profile(string $id): SiteProfile
    {
        return SiteProfile::fromArray(['id' => $id, 'storage' => $this->storage, 'remote' => ['url' => AgentHost::URL, 'secret' => $this->host->secret]]);
    }

    private function service(): BackupService
    {
        return new BackupService(
            $this->profiles,
            PluginRegistry::load(),
            new \ThreadSafe\Engine\RunStore($this->central . '/data/runs'),
            $this->central . '/data',
            fn (): Budget => $this->budget,
            fn (): int => $this->host->now,
            null,
            null,
            fn (RemoteSettings $remote): AgentClient => new AgentClient($remote, $this->host->transport, fn (): int => $this->host->now),
        );
    }

    private function catalog(): CatalogService
    {
        return new CatalogService($this->profiles, new \ThreadSafe\Engine\RunStore($this->central . '/data/runs'), null, fn (): int => $this->host->now);
    }

    /**
     * Ticks a run until it ends.
     *
     * @return list<string> the lines of progress, in order
     */
    private function runToTheEnd(BackupService $service, Run $run, int $limit = 400, int $advance = 0): array
    {
        $lines = [];
        for ($i = 0; $i < $limit; ++$i) {
            $run = $service->tick($run->id);
            $lines[] = (string) $run->progress;
            if ($run->status !== RunStatus::Running) {
                return $lines;
            }
            $this->host->now += $advance;
        }
        self::fail('The run did not end: ' . end($lines));
    }

    /** @return list<string> the files in the storage that belong to a backup (the protection files of the storage are not) */
    private function backupFiles(): array
    {
        return array_values(array_filter(array_map('basename', glob($this->storage . '/*') ?: []), static fn (string $file): bool => BackupName::fromFile($file) !== null));
    }

    /** @return list<string> the actions that were asked of the agent, in order */
    private function asked(): array
    {
        return array_map(static function (array $entry): string {
            parse_str((string) parse_url($entry['uri'], PHP_URL_QUERY), $query);

            $api = $query['api'] ?? '';

            return is_string($api) ? $api : '';
        }, $this->host->transport->log);
    }

    // ------------------------------------------------------------------------------------------------- a backup

    public function testTheBackupOfARemoteProfileIsMadeFetchedAndListedLikeAnyOther(): void
    {
        $service = $this->service();
        $run = $service->startWeb('shop');

        $this->runToTheEnd($service, $run);

        $run = $service->find($run->id);
        self::assertSame(RunStatus::Finished, $run->status);
        $result = $service->result($run) ?? [];
        self::assertTrue($result['remote']);
        self::assertSame('ok', $result['status']);
        self::assertGreaterThan(0, $result['files']);
        self::assertMatchesRegularExpression('/^shop_\d{8}-\d{6}_[0-9a-f]{8}$/D', $result['backup']);
        self::assertSame(100, $service->progress($run)['percent']);

        $entries = $this->catalog()->backups('shop');
        self::assertCount(1, $entries);
        self::assertSame($result['backup'], $entries[0]->name->base());
        self::assertSame('complete', $entries[0]->condition);
        foreach ($result['parts'] as $part) {
            self::assertFileExists($this->storage . '/' . $part);
        }
        self::assertSame([], glob($this->storage . '/.work-*') ?: [], 'the work directory is gone');
        // the site was told, in the order of the plan: status, start, ticks, list, parts, done
        $asked = $this->asked();
        self::assertSame('status', $asked[0]);
        self::assertContains('start', $asked);
        self::assertContains('list', $asked);
        self::assertSame('done', $asked[array_key_last($asked)]);
    }

    public function testTheFetchedBackupIsTheOneOnTheSiteByteForByte(): void
    {
        $service = $this->service();
        $this->runToTheEnd($service, $service->startWeb('shop'));
        $result = $service->result($service->find($service->runs()[0]->id)) ?? [];
        $onSite = $this->host->client()->backups()[0];

        foreach ($onSite['parts'] as $part) {
            self::assertSame($part['sha256'], hash_file('sha256', $this->storage . '/' . $part['file']));
        }
        self::assertSame($result['backup'], $onSite['backup']);
        self::assertSame($onSite['sidecar']['sha256'] ?? null, hash_file('sha256', $this->storage . '/' . $result['backup'] . '.json'), 'the sidecar file is fetched, not made again');
    }

    public function testATickThatHasNoTimeLeftDoesOneStepAndTheRunStillEnds(): void
    {
        $this->budget = new Budget(0.0);
        $service = $this->service();
        $run = $service->startWeb('shop');
        $this->host->transport->chunk = 200;   // a part comes in small pieces: the tick stops in the middle of it

        $lines = $this->runToTheEnd($service, $run);

        self::assertGreaterThan(8, count($lines), 'many small ticks');
        $result = $service->result($service->find($run->id)) ?? [];
        foreach ($result['parts'] as $part) {
            self::assertFileExists($this->storage . '/' . $part);
        }
        self::assertSame('complete', $this->catalog()->backups('shop')[0]->condition);
    }

    public function testAScheduledRunInOneProcessGoesThroughToTheEnd(): void
    {
        $service = $this->service();
        $run = $service->startScheduled('shop', true);

        $finished = $service->complete($run->id);

        self::assertSame(RunStatus::Finished, $finished->status);
        self::assertSame('schedule', BackupState::fromArray($finished->state)->source);
        self::assertCount(1, $this->catalog()->backups('shop'));
    }

    // ------------------------------------------------------------------------------------------------- a broken transfer, a taken-up backup

    public function testATransferThatBreaksOffGoesOnFromTheBytesThatAreThereAfterAPause(): void
    {
        $this->budget = new Budget(1000.0);   // a tick that may wait: it does not sleep, the next one looks again
        $service = $this->service();
        $run = $service->startWeb('shop');
        $this->host->transport->intercept = function (string $action): ?AgentResponse {
            if ($action === 'part' && $this->host->transport->cutNextDownloadAfter === null && !$this->cut) {
                $this->cut = true;
                $this->host->transport->cutNextDownloadAfter = 300;
            }

            return null;
        };

        $lines = $this->runToTheEnd($service, $run, advance: 15);

        self::assertNotEmpty(array_filter($lines, static fn (string $line): bool => str_contains($line, 'trying again') || str_contains($line, 'waiting')), 'the pause was shown');
        $ranges = array_filter($this->host->transport->log, static fn (array $e): bool => isset($e['headers']['range']));
        self::assertNotSame([], $ranges, 'the part went on from where it stopped');
        self::assertSame('complete', $this->catalog()->backups('shop')[0]->condition);
    }

    /** @var bool whether the cut was made (for the test above) */
    private bool $cut = false;

    public function testABackupThatAnEarlierTransferLeftOnTheSiteIsTakenUpInsteadOfMakingAnother(): void
    {
        $left = $this->host->backup();   // made on the site, never fetched
        $this->host->transport->log = [];
        $service = $this->service();

        $this->runToTheEnd($service, $service->startScheduled('shop', false));

        self::assertNotContains('start', $this->asked(), 'no new backup was made on the site');
        $result = $service->result($service->find($service->runs()[0]->id)) ?? [];
        self::assertSame($left, $result['backup']);
        self::assertTrue($result['caughtUp']);
        self::assertSame(1, $result['warnings']);
        self::assertCount(1, $this->catalog()->backups('shop'));
    }

    public function testAnOldBackupOnTheSiteIsNotTakenUpAndANewOneIsMade(): void
    {
        $this->host->backup();
        $this->host->now += 3 * 86400;   // older than a day: the schedule wants a backup of today
        $this->host->transport->log = [];
        $service = $this->service();

        $this->runToTheEnd($service, $service->startScheduled('shop', false));

        self::assertContains('start', $this->asked());
        self::assertFalse(($service->result($service->find($service->runs()[0]->id)) ?? [])['caughtUp']);
    }

    /** Asked for by a person or a program, a backup is of the site as it is now, whatever an earlier transfer left there. */
    public function testABackupAskedForIsMadeNewThoughTheSiteStillHoldsAnEarlierOne(): void
    {
        foreach (['startWeb', 'startRequested'] as $door) {
            $left = $this->host->backup();
            file_put_contents($this->host->site . '/page.txt', "changed before $door");
            $this->host->now += 20 * 3600;
            $asked = $this->host->now;
            $service = $this->service();

            $run = $door === 'startWeb' ? $service->startWeb('shop') : $service->startRequested('shop', false);
            $this->runToTheEnd($service, $run);

            $result = $service->result($service->find($run->id)) ?? [];
            $name = BackupName::parse((string) ($result['backup'] ?? ''));
            self::assertNotNull($name, $door);
            self::assertNotSame($left, $name->base(), $door);
            self::assertFalse($result['caughtUp'], $door);
            self::assertGreaterThanOrEqual($asked, $name->time->getTimestamp(), $door);
            $part = (new \ThreadSafe\Storage\BackupCatalog(new \ThreadSafe\Storage\LocalStorage($this->storage)))->archiveParts($name)[0] ?? '';
            self::assertSame("changed before $door", shell_exec('unzip -p ' . escapeshellarg((string) $part) . " '*page.txt'"), $door);
        }
    }

    /** A run that was already going on at the site may have read the files before the backup was asked for. */
    public function testARunThatWasGoingOnAtTheSiteIsFinishedAndThenANewBackupIsMade(): void
    {
        $this->host->client()->start();   // begun before, and left unfinished
        $this->host->transport->log = [];
        $service = $this->service();
        $run = $service->startRequested('shop', false);

        $this->runToTheEnd($service, $run);

        self::assertSame(2, count(array_keys($this->asked(), 'start', true)), 'the run that went on was taken up, then another was started');
        self::assertCount(1, $this->catalog()->backups('shop'), 'only the new one is fetched');
    }

    // ------------------------------------------------------------------------------------------------- what will not pass

    public function testAnAgentThatSaysNothingEndsTheRunWithWhatToDo(): void
    {
        $this->host->config->enable(false);
        $service = $this->service();
        $run = $service->startWeb('shop');

        try {
            $service->tick($run->id);
            self::fail('the agent does not answer');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('does not answer', $e->getMessage());
            self::assertStringContainsString('page "The agent"', $e->getMessage());
        }
    }

    public function testAClockThatIsOffEndsTheRunWithTheTimeOfTheSite(): void
    {
        $service = new BackupService($this->profiles, PluginRegistry::load(), new \ThreadSafe\Engine\RunStore($this->central . '/data/runs'), $this->central . '/data', fn (): Budget => $this->budget, fn (): int => $this->host->now - 900, null, null,
            fn (RemoteSettings $remote): AgentClient => new AgentClient($remote, $this->host->transport, fn (): int => $this->host->now - 900));
        $run = $service->startWeb('shop');

        try {
            $service->tick($run->id);
            self::fail('the clocks differ');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('clocks', $e->getMessage());
            self::assertStringContainsString(gmdate('Y-m-d H:i:s', $this->host->now), $e->getMessage());
        }
    }

    public function testAProfileIdThatIsNotTheOneOfThePairingIsToldBeforeAnythingIsMade(): void
    {
        $this->profiles->save($this->profile('other'));
        $service = $this->service();
        $run = $service->startWeb('other');

        try {
            $service->tick($run->id);
            self::fail('the ids differ');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('under the profile id "shop"', $e->getMessage());
            self::assertStringContainsString('"other"', $e->getMessage());
        }
        self::assertNotContains('start', $this->asked());
    }

    public function testAnApiOfAnotherVersionIsToldWithWhichSideToUpdate(): void
    {
        $this->host->transport->intercept = static fn (string $action): ?AgentResponse => $action === 'status'
            ? new AgentResponse(200, body: '{"api":2,"profile":{"id":"shop","ready":true}}')
            : null;
        $service = $this->service();
        $run = $service->startWeb('shop');

        try {
            $service->tick($run->id);
            self::fail('another version');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('update the older side', $e->getMessage());
        }
    }

    public function testABackupThatFailedOnTheSiteEndsTheRunWithItsReason(): void
    {
        $this->host->transport->intercept = static fn (string $action): ?AgentResponse => $action === 'tick'
            ? new AgentResponse(200, body: '{"status":"failed","error":"The disk or the quota of this host is full.","progress":"","percent":10}')
            : null;
        $service = $this->service();

        try {
            $this->runToTheEnd($service, $service->startWeb('shop'));
            self::fail('the backup on the site failed');
        } catch (StepFailed $e) {
            self::assertStringContainsString('The backup on the site failed', $e->getMessage());
            self::assertStringContainsString('quota of this host is full', $e->getMessage());
        }
    }

    public function testASiteThatCannotBeReachedIsTriedAgainAndThenGivenUp(): void
    {
        $this->budget = new Budget(1000.0);
        $this->host->transport->intercept = static fn (string $action): AgentResponse => new AgentResponse(0, error: 'connection refused');
        $service = $this->service();
        $run = $service->startWeb('shop');

        try {
            $this->runToTheEnd($service, $run, advance: 200);
            self::fail('the site never answers');
        } catch (StepFailed $e) {
            self::assertStringContainsString('after 6 tries in a row', $e->getMessage());
            self::assertStringContainsString('connection refused', $e->getMessage());
        }
    }

    public function testNamesThatTheSiteMakesUpAreNotTrustedAsFileNames(): void
    {
        $name = $this->host->backup();
        $real = $this->host->client()->backups()[0];
        $evil = ['backups' => [['backup' => $name, 'time' => '', 'status' => 'ok', 'complete' => true, 'encrypted' => false, 'size' => 1,
            'parts' => [['file' => '../../evil.zip', 'size' => 10, 'sha256' => str_repeat('a', 64)]], 'sidecar' => $real['sidecar']]]];
        $this->host->transport->intercept = function (string $action) use ($evil): ?AgentResponse {
            static $listed = 0;
            // the first list (taking up) and the second (the listing of the run) both carry the bad name
            return $action === 'list' && ++$listed >= 1 ? new AgentResponse(200, body: (string) json_encode($evil)) : null;
        };
        $service = $this->service();

        try {
            $this->runToTheEnd($service, $service->startScheduled('shop', false));
            self::fail('a bad name must be refused');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('does not belong to the backup', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->central . '/evil.zip');
        self::assertFileDoesNotExist(dirname($this->storage) . '/evil.zip');
    }

    public function testASidecarFileAsLargeAsAnArchiveIsNotFetched(): void
    {
        $name = $this->host->backup();
        $real = $this->host->client()->backups()[0];
        self::assertNotNull($real['sidecar']);
        $large = ['backups' => [[...$real, 'sidecar' => [...$real['sidecar'], 'size' => RemoteBackupRun::MAX_SIDECAR + 1]]]];
        $this->host->transport->intercept = static fn (string $action): ?AgentResponse => $action === 'list' ? new AgentResponse(200, body: (string) json_encode($large)) : null;
        $service = $this->service();

        try {
            $this->runToTheEnd($service, $service->startScheduled('shop', false));
            self::fail('a sidecar file of that size must be refused');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('sidecar file of', $e->getMessage());
        }
        self::assertSame([], $this->backupFiles(), 'nothing of ' . $name . ' was fetched');
    }

    // ------------------------------------------------------------------------------------------------- the name of a fetched backup

    /**
     * A whole backup in the central storage, as an earlier run left it.
     *
     * @return array{string, array<string, string>} the name of the backup and its files with their contents
     */
    private function backupThatIsHere(): array
    {
        $service = $this->service();
        $this->runToTheEnd($service, $service->startWeb('shop'));
        $name = $this->catalog()->backups('shop')[0]->name->base();
        $files = [];
        foreach ($this->backupFiles() as $file) {
            if (!str_ends_with($file, '.json')) {
                file_put_contents($this->storage . '/' . $file, 'kept here');
            }
            $files[$file] = (string) file_get_contents($this->storage . '/' . $file);
        }
        foreach ($service->runs() as $run) {
            $service->dismiss($run->id);
        }

        return [$name, $files];
    }

    private function theSiteAnswersWith(string $name): void
    {
        $this->host->transport->intercept = static fn (string $action): ?AgentResponse => $action === 'tick'
            ? new AgentResponse(200, body: (string) json_encode(['status' => 'finished', 'backup' => $name, 'percent' => 100, 'progress' => '', 'error' => '']))
            : null;
    }

    /** @param array<string, string> $files */
    private function assertUnchanged(array $files): void
    {
        self::assertSame(array_keys($files), $this->backupFiles());
        foreach ($files as $file => $content) {
            self::assertSame($content, file_get_contents($this->storage . '/' . $file), $file);
        }
    }

    public function testANameIsTakenOnce(): void
    {
        [$name, $files] = $this->backupThatIsHere();
        $this->theSiteAnswersWith($name);
        $service = $this->service();

        try {
            $this->runToTheEnd($service, $service->startWeb('shop'));
            self::fail('the name is taken');
        } catch (GuardFailed $e) {
            self::assertStringContainsString('already holds files under that name', $e->getMessage());
        }
        $this->assertUnchanged($files);
        self::assertSame([], glob($this->storage . '/.work-*') ?: []);
    }

    public function testAFailedRunCleansUpItsOwnFilesOnly(): void
    {
        [$name, $files] = $this->backupThatIsHere();
        $this->theSiteAnswersWith($name);
        $finished = $this->host->transport->intercept;
        self::assertNotNull($finished);
        $this->host->transport->intercept = static fn (string $action): ?AgentResponse => $action === 'part'
            ? new AgentResponse(404, body: (string) json_encode(['error' => 'no-part', 'message' => 'There is no such part.']))
            : $finished($action);
        $this->budget = new Budget(0.0);
        $service = $this->service();

        try {
            $this->runToTheEnd($service, $service->startWeb('shop'));
            self::fail('the run must fail');
        } catch (GuardFailed | StepFailed) {
        }
        $this->assertUnchanged($files);
    }

    public function testGivingUpCleansUpItsOwnFilesOnly(): void
    {
        $this->budget = new Budget(0.0);
        $service = $this->service();
        $run = $service->startWeb('shop');
        $name = '';
        for ($i = 0; $i < 100 && $name === ''; ++$i) {
            $name = BackupState::fromArray($service->tick($run->id)->state)->backup;
        }
        self::assertNotSame('', $name, 'the run has taken a name');

        // the work directory was cleared away in the meantime
        $work = $this->storage . '/.work-' . $name;
        foreach (array_diff(scandir($work) ?: [], ['.', '..']) as $file) {
            unlink($work . '/' . $file);
        }
        rmdir($work);
        file_put_contents($this->storage . '/' . $name . '.zip', 'kept here');

        $service->abandon($run->id);

        self::assertSame('kept here', file_get_contents($this->storage . '/' . $name . '.zip'));
    }

    public function testABackupThatAnotherRunIsFetchingIsNotTakenUp(): void
    {
        $left = $this->host->backup();
        mkdir($this->storage . '/.work-' . $left);
        file_put_contents($this->storage . '/.work-' . $left . '/.owner', 'another run');
        $this->host->now += 2;
        $this->host->transport->log = [];
        $service = $this->service();

        $this->runToTheEnd($service, $service->startScheduled('shop', false));

        self::assertContains('start', $this->asked(), 'a new backup was made instead');
        self::assertFileDoesNotExist($this->storage . '/' . $left . '.json');
        self::assertSame('another run', file_get_contents($this->storage . '/.work-' . $left . '/.owner'));
    }

    public function testTheSidecarFileOfAFetchedBackupIsSettledHere(): void
    {
        $left = $this->host->backup();
        $file = $this->host->workspace->storage() . '/' . $left . '.json';
        $sidecar = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($sidecar);
        file_put_contents($file, json_encode([...$sidecar, 'pinned' => true, 'source' => 'request']));
        $service = $this->service();

        $this->runToTheEnd($service, $service->startScheduled('shop', false));

        $entry = $this->catalog()->backups('shop')[0];
        self::assertSame($left, $entry->name->base());
        self::assertFalse($entry->sidecar?->pinned);
        self::assertSame('schedule', $entry->sidecar->source);
    }

    // ------------------------------------------------------------------------------------------------- giving up

    public function testGivingUpAsksTheSiteToGiveUpItsRunAndRemovesWhatWasFetched(): void
    {
        $this->budget = new Budget(0.0);
        $service = $this->service();
        $run = $service->startWeb('shop');
        $service->tick($run->id);   // status, then start: the site makes the backup in the ticks that follow
        $service->tick($run->id);
        self::assertContains('start', $this->asked());

        $service->abandon($run->id);

        self::assertContains('abort', $this->asked(), 'the site is asked to give its run up');
        self::assertSame([], $service->runs());
        self::assertSame([], $this->backupFiles());
    }

    public function testGivingUpInTheMiddleOfAPartRemovesThePartAndTheWorkDirectory(): void
    {
        $this->budget = new Budget(0.0);
        $service = $this->service();
        $run = $service->startWeb('shop');
        $this->host->transport->chunk = 100;
        $stopped = false;
        for ($i = 0; $i < 100 && !$stopped; ++$i) {
            $service->tick($run->id);
            $stopped = glob($this->storage . '/.work-*/*') !== [] && glob($this->storage . '/.work-*/*') !== false;
        }
        self::assertTrue($stopped, 'a part is half fetched');

        $service->abandon($run->id);

        self::assertSame([], glob($this->storage . '/.work-*') ?: []);
        self::assertSame([], $this->backupFiles(), 'only the protection files of the storage are left');
    }

    public function testARemoteRunHasAStateThatEveryReaderOfARunUnderstands(): void
    {
        $service = $this->service();
        $run = $service->startWeb('shop');

        $state = BackupState::fromArray($run->state);

        self::assertSame(BackupState::REMOTE, $state->phase);
        self::assertSame('start', $state->remote['step'] ?? null);
        self::assertSame('active', $service->state($run), 'a web run is active while its last tick is recent');
        self::assertSame(0, $service->progress($run)['percent']);
    }
}
