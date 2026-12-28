<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\AdminBrowser;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * The statistics page: the number of backups and the share of the space of every site.
 */
final class StatisticsPageTest extends TestCase
{
    use TempDirectory;

    private BackupFixture $fixture;

    private AdminBrowser $browser;

    protected function setUp(): void
    {
        $this->fixture = new BackupFixture($this->tempDirectory());
        $this->browser = new AdminBrowser($this->fixture->data);
        $this->browser->install();
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function page(): string
    {
        $this->browser->login();
        $response = $this->browser->get('/statistics');
        self::assertSame(200, $response->status);

        return $response->body;
    }

    public function testItIsNotShownWithoutALogin(): void
    {
        $response = $this->browser->get('/statistics');

        self::assertNotSame(200, $response->status);
        self::assertStringNotContainsString('Space by site', $response->body);
    }

    public function testTheMenuLeadsToItAndMarksIt(): void
    {
        $page = $this->page();

        self::assertMatchesRegularExpression('~<a href="/statistics" title="Statistics" aria-current="page">~', $page);
        self::assertStringContainsString('<h1>Statistics</h1>', $page);
    }

    public function testEverySiteHasARowWithItsNumbersAndABar(): void
    {
        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => 'empty', 'name' => 'A <b> site', 'type' => 'generic', 'path' => $this->fixture->site, 'storage' => $this->fixture->storageDirectory]));
        $this->fixture->backup();

        $page = $this->page();

        self::assertStringContainsString('<dt>Sites</dt><dd>2</dd>', $page);
        self::assertStringContainsString('<dt>Backups</dt><dd>1</dd>', $page);
        self::assertStringContainsString('<dt>Space used</dt><dd>1 MB</dd>', $page);
        self::assertStringContainsString('<dt>Sites without a backup</dt><dd>1</dd>', $page);
        self::assertStringContainsString('<th scope="row"><a href="/profiles/blog">blog</a>', $page);
        self::assertStringContainsString('<td class="num" data-label="Backups">1 / &ndash;</td><td class="num" data-label="On request">0 / 3</td><td class="num" data-label="Pinned">0</td><td class="num" data-label="Faulty">0</td><td class="num" data-label="Space">1 MB<span class="share">100.0 %</span></td>', $page);
        self::assertStringContainsString('<a href="/profiles/empty">A &lt;b&gt; site</a>', $page);
        self::assertStringContainsString('<td class="num" data-label="Backups">0 / &ndash;</td><td class="num" data-label="On request">0 / 3</td><td class="num" data-label="Pinned">0</td><td class="num" data-label="Faulty">0</td><td class="num" data-label="Space">0 KB<span class="share">0.0 %</span></td>', $page);
        self::assertSame(2, substr_count($page, 'class="track"'));
        self::assertSame(1, substr_count($page, '<rect class="value" width="100.00%"'), 'no bar for a site without space');
        self::assertStringNotContainsString(' style=', $page, 'the content security policy forbids it');
        self::assertStringNotContainsString('unfinished or incomplete', $page);
    }

    public function testTheNumberOfBackupsStandsBesideWhatTheRetentionKeeps(): void
    {
        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => 'blog', 'type' => 'generic', 'path' => $this->fixture->site, 'storage' => $this->fixture->storageDirectory, 'retention' => ['keep' => 5]]));
        $pinned = $this->fixture->backup();
        $storage = $this->fixture->storage();
        $storage->writeSidecar($pinned, $storage->readSidecar($pinned)->withPinned(true));

        $page = $this->page();

        self::assertStringContainsString('<td class="num" data-label="Backups">0 / 5</td><td class="num" data-label="On request">0 / 3</td><td class="num" data-label="Pinned">1</td><td class="num" data-label="Faulty">0</td>', $page);
    }

    public function testWhatBrokenBackupsTakeIsNamed(): void
    {
        $name = $this->fixture->storage()->newName('blog', new \DateTimeImmutable('2026-01-02 03:04:05 UTC'));
        mkdir($this->fixture->storageDirectory, 0700, true);
        file_put_contents($this->fixture->storageDirectory . '/' . $name->base() . '.zip.part', str_repeat('.', 2048));

        $page = $this->page();

        self::assertStringContainsString('<dt>Backups</dt><dd>0</dd>', $page);
        self::assertStringContainsString('<span class="share-note">2 KB of it in unfinished or incomplete backups</span>', $page);
        self::assertStringContainsString('2 KB of the space used is in unfinished or incomplete backups, which the dashboard does not count.', $page);
    }

    public function testWithoutSitesItSaysSoAndOffersToMakeOne(): void
    {
        $this->fixture->profiles->delete('blog');

        $page = $this->page();

        self::assertStringContainsString('There are no sites yet.', $page);
        self::assertStringContainsString('<a href="/new-profile">Make a profile</a>', $page);
        self::assertStringNotContainsString('<table', $page);
        self::assertStringNotContainsString('<dl class="stats">', $page);
    }
}
