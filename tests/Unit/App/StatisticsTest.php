<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\App;

use PHPUnit\Framework\TestCase;
use ThreadSafe\App\Statistics;
use ThreadSafe\Backup\BackupName;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;

final class StatisticsTest extends TestCase
{
    use TempDirectory;

    private BackupFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new BackupFixture($this->tempDirectory());
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function profile(string $id, ?string $storage = null): void
    {
        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => $id, 'type' => 'generic', 'path' => $this->fixture->site, 'storage' => $storage ?? $this->fixture->storageDirectory]));
    }

    private function sizeOf(BackupName $backup): int
    {
        return $this->fixture->storage()->readSidecar($backup)->size();
    }

    public function testWithoutSitesThereIsNothingToCount(): void
    {
        $this->fixture->profiles->delete('blog');

        self::assertSame(['sites' => [], 'totals' => ['sites' => 0, 'withoutBackups' => 0, 'backups' => 0, 'bytes' => 0, 'leftover' => 0]], (new Statistics($this->fixture->profiles))->build());
    }

    public function testEverySiteHasItsBackupsItsSpaceAndItsShareTheLargestFirst(): void
    {
        $this->profile('archive'); // no backup; shares the storage directory with the others
        $this->profile('shop');
        $first = $this->fixture->backup();
        $blog = $this->sizeOf($first);
        $shop = $this->sizeOf($this->fixture->backup([], 'shop')) + $this->sizeOf($this->fixture->backup([], 'shop'));

        $statistics = (new Statistics($this->fixture->profiles))->build();

        self::assertSame(['shop', 'blog', 'archive'], array_map(static fn (array $site): string => $site['profile']->id, $statistics['sites']));
        self::assertSame([2, 1, 0], array_column($statistics['sites'], 'backups'));
        self::assertSame([$shop, $blog, 0], array_column($statistics['sites'], 'bytes'));
        self::assertSame(['sites' => 3, 'withoutBackups' => 1, 'backups' => 3, 'bytes' => $shop + $blog, 'leftover' => 0], $statistics['totals']);
        self::assertEqualsWithDelta($shop * 100 / ($shop + $blog), $statistics['sites'][0]['share'], 0.001);
        self::assertEqualsWithDelta(100.0, array_sum(array_column($statistics['sites'], 'share')), 0.001);
        self::assertSame(0.0, $statistics['sites'][2]['share']);
    }

    public function testSitesWithoutAnyBackupHaveNoShareAndStandByName(): void
    {
        $this->profile('archive');

        $statistics = (new Statistics($this->fixture->profiles))->build();

        self::assertSame(['archive', 'blog'], array_map(static fn (array $site): string => $site['profile']->id, $statistics['sites']));
        self::assertSame([0.0, 0.0], array_column($statistics['sites'], 'share'));
        self::assertSame(2, $statistics['totals']['withoutBackups']);
    }

    public function testWhatIsLeftOfBrokenBackupsTakesSpaceButIsNoBackup(): void
    {
        $broken = $this->fixture->backup();
        $part = $this->fixture->storageDirectory . '/' . $this->fixture->storage()->readSidecar($broken)->parts[0]->file;
        file_put_contents($part, 'x', FILE_APPEND); // not the size the sidecar file says: incomplete
        $unfinished = $this->fixture->storage()->newName('blog', new \DateTimeImmutable('2026-01-02 03:04:05 UTC'));
        file_put_contents($this->fixture->storageDirectory . '/' . $unfinished->base() . '.zip.part', str_repeat('.', 1000));
        clearstatcache();
        $expected = (int) filesize($part) + (int) filesize($this->fixture->storage()->sidecarPath($broken)) + 1000;

        $statistics = (new Statistics($this->fixture->profiles))->build();

        self::assertSame(0, $statistics['sites'][0]['backups']);
        self::assertSame($expected, $statistics['sites'][0]['leftover']);
        self::assertSame($expected, $statistics['sites'][0]['bytes']);
        self::assertSame($expected, $statistics['totals']['leftover']);
    }

    public function testCountingWritesNoSidecarFile(): void
    {
        $backup = $this->fixture->backup();
        $sidecar = $this->fixture->storage()->sidecarPath($backup);
        unlink($sidecar);

        $statistics = (new Statistics($this->fixture->profiles))->build();

        self::assertSame(1, $statistics['sites'][0]['backups']);
        self::assertGreaterThan(1_000_000, $statistics['sites'][0]['bytes']);
        self::assertFileDoesNotExist($sidecar);
    }

    public function testAStorageDirectoryThatDoesNotExistYetIsEmpty(): void
    {
        $this->profile('new', $this->fixture->storageDirectory . '-not-there');

        $statistics = (new Statistics($this->fixture->profiles))->build();

        self::assertSame([0, 0], array_column($statistics['sites'], 'backups'));
        self::assertDirectoryDoesNotExist($this->fixture->storageDirectory . '-not-there');
    }
}
