<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Api\ApiClient;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiHolding;
use ThreadSafe\Api\ApiHolds;
use ThreadSafe\Api\ApiJob;
use ThreadSafe\Api\ApiJobStore;
use ThreadSafe\Api\ApiRefusal;
use ThreadSafe\App\CatalogService;
use ThreadSafe\App\RetentionService;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Engine\Executor;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * Holding backups, and the retention of the backups made on request.
 */
final class ApiHoldTest extends TestCase
{
    use TempDirectory;

    private BackupFixture $fixture;

    private ApiClient $client;

    protected function setUp(): void
    {
        $this->fixture = new BackupFixture($this->tempDirectory());
        $this->client = (new ApiClientStore($this->fixture->data . '/api-clients.json'))->add('threadcare', ['blog'], '');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function holding(): ApiHolding
    {
        return new ApiHolding($this->fixture->data, $this->fixture->profiles);
    }

    /** A backup that the client was answered with. */
    private function answered(string $source = 'request'): string
    {
        $name = $this->fixture->backup(['source' => $source])->base();
        (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->change(function (array &$jobs) use ($name): void {
            $id = 'job' . count($jobs);
            $jobs[$id] = new ApiJob($id, 'threadcare', 'blog', $id, '', ApiJob::DONE, time(), time(), backup: ['name' => $name]);
        });

        return $name;
    }

    private function pinned(string $backup): bool
    {
        foreach ((new BackupCatalog($this->fixture->storage()))->entries('blog', false) as $entry) {
            if ($entry->name->base() === $backup) {
                return $entry->sidecar?->pinned === true;
            }
        }
        self::fail('the backup is gone');
    }

    private function refused(callable $call): string
    {
        try {
            $call();
        } catch (ApiRefusal $e) {
            return $e->reason;
        }
        self::fail('not refused');
    }

    public function testAHeldBackupIsPinnedUntilItIsReleased(): void
    {
        $backup = $this->answered();

        self::assertTrue($this->holding()->hold($this->client, 'blog', $backup));
        self::assertTrue($this->holding()->hold($this->client, 'blog', $backup), 'twice is once');
        self::assertTrue($this->pinned($backup));
        self::assertFalse($this->holding()->release($this->client, 'blog', $backup));
        self::assertFalse($this->pinned($backup));
        self::assertFalse($this->holding()->release($this->client, 'blog', $backup));
    }

    public function testAProfileThatAClientLosesIsReleased(): void
    {
        $backup = $this->answered();
        $this->holding()->hold($this->client, 'blog', $backup);
        $lost = new ApiClient('threadcare', $this->client->secret, ['wiki'], '');

        $this->holding()->releaseAll($lost, ['blog']);
        self::assertTrue($this->pinned($backup), 'a profile that stays keeps its holds');

        $this->holding()->releaseAll($lost, $lost->profiles);
        self::assertFalse($this->pinned($backup));
    }

    public function testAReleaseLeavesThePinOfAPersonAndOfAnotherClient(): void
    {
        $catalog = new CatalogService($this->fixture->profiles, $this->fixture->runs);
        $before = $this->answered();
        $catalog->pin('blog', $before, true);
        $this->holding()->hold($this->client, 'blog', $before);
        self::assertTrue($this->holding()->release($this->client, 'blog', $before), 'pinned by the person before');

        $after = $this->answered();
        $this->holding()->hold($this->client, 'blog', $after);
        (new ApiHolds($this->fixture->data . '/api-holds.json'))->byPerson('blog', $after, true);
        self::assertTrue($this->holding()->release($this->client, 'blog', $after), 'pinned by the person afterwards');

        $shared = $this->answered();
        $other = new ApiClient('other', $this->client->secret, ['blog'], '');
        (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->change(function (array &$jobs) use ($shared): void {
            $jobs['o'] = new ApiJob('o', 'other', 'blog', 'o', '', ApiJob::DONE, time(), time(), backup: ['name' => $shared]);
        });
        $this->holding()->hold($this->client, 'blog', $shared);
        $this->holding()->hold($other, 'blog', $shared);
        self::assertTrue($this->holding()->release($this->client, 'blog', $shared));
        self::assertFalse($this->holding()->release($other, 'blog', $shared));
        self::assertFalse($this->pinned($shared));
    }

    public function testWhatCannotBeHeld(): void
    {
        $foreign = $this->fixture->backup()->base();
        self::assertSame('not-yours', $this->refused(fn () => $this->holding()->hold($this->client, 'blog', $foreign)));
        self::assertSame('unknown-backup', $this->refused(fn () => $this->holding()->hold($this->client, 'blog', 'blog_none')));
        self::assertSame('unknown-profile', $this->refused(fn () => $this->holding()->hold($this->client, 'shop', $foreign)));

        for ($i = 0; $i < ApiHolding::LIMIT; $i++) {
            $this->holding()->hold($this->client, 'blog', $this->answered());
        }
        $fourth = $this->answered();
        self::assertSame('hold-limit', $this->refused(fn () => $this->holding()->hold($this->client, 'blog', $fourth)));

        $this->holding()->releaseAll($this->client);
        self::assertSame([], (new ApiHolds($this->fixture->data . '/api-holds.json'))->all());
        self::assertTrue($this->holding()->hold($this->client, 'blog', $fourth));
    }

    public function testRequestedBackupsHaveTheirOwnNumberAndDoNotCountForKeep(): void
    {
        $manual = [$this->answered('manual'), $this->answered('manual')];
        $requested = [];
        for ($i = 0; $i < 4; $i++) {
            $requested[] = $this->answered();
            sleep(1); // the names order the backups by the second
        }
        $service = RetentionService::create($this->fixture->data);
        $profile = $this->fixture->profiles->load('blog');

        $plan = $service->automatic($profile);
        self::assertNotNull($plan, 'without rules, the requested ones are limited all the same');
        self::assertSame([$requested[0]], array_map(static fn ($action): string => $action->base(), $plan->delete));

        $this->fixture->profiles->save(SiteProfile::fromArray($profile->toArray() + ['retention' => ['keep' => 2, 'keepRequested' => 1]]));
        $deleted = array_map(static fn ($action): string => $action->base(), $service->apply($this->fixture->profiles->load('blog'))->delete);
        self::assertEqualsCanonicalizing([$requested[1], $requested[2]], $deleted, 'both manual ones stay under keep 2');
        self::assertFileExists($this->fixture->storageDirectory . '/' . $manual[0] . '.json');
    }
}
