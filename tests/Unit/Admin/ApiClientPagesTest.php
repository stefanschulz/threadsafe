<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiJob;
use ThreadSafe\Api\ApiJobStore;
use ThreadSafe\App\TriggerService;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\AdminBrowser;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * The section *API* of the System page, what the list of backups says of a requested one, and the heartbeat of a requested worker.
 */
final class ApiClientPagesTest extends TestCase
{
    use TempDirectory;

    private BackupFixture $fixture;

    private AdminBrowser $browser;

    protected function setUp(): void
    {
        $this->fixture = new BackupFixture($this->tempDirectory());
        $this->browser = new AdminBrowser($this->fixture->data);
        $this->browser->install();
        $this->browser->login();
        $this->browser->get('/');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testAClientIsMadeAndRemovedInTheBrowser(): void
    {
        self::assertStringContainsString('There is no client', $this->page());

        $made = $this->browser->post('/system/api/add', ['name' => 'threadcare', 'profile_blog' => '1', 'url' => 'https://backup.example']);
        self::assertSame(200, $made->status);
        self::assertStringContainsString('tsc1:', $made->body);
        $client = (new ApiClientStore($this->fixture->data . '/api-clients.json'))->find('threadcare');
        self::assertSame(['blog'], $client?->profiles);
        self::assertStringNotContainsString($client->secret, $made->body . $this->page());
        self::assertStringNotContainsString('tsc1:', $this->page());
        self::assertStringContainsString('threadcare', $this->page());

        $this->browser->post('/system/api/remove', ['name' => 'threadcare']);
        self::assertSame([], (new ApiClientStore($this->fixture->data . '/api-clients.json'))->all());
    }

    public function testTheProfilesOfAClientAreChangedInTheBrowser(): void
    {
        $this->browser->post('/system/api/add', ['name' => 'threadcare', 'profile_blog' => '1', 'url' => 'https://backup.example']);
        $store = new ApiClientStore($this->fixture->data . '/api-clients.json');
        $before = $store->find('threadcare');
        self::assertStringContainsString('Change profiles', $this->page());

        self::assertSame(303, $this->browser->post('/system/api/profiles', ['name' => 'threadcare'])->status);
        self::assertSame(['blog'], $store->find('threadcare')?->profiles, 'a client keeps at least one profile');

        $this->fixture->profiles->save(SiteProfile::fromArray(['id' => 'wiki', 'name' => 'Wiki', 'type' => 'generic', 'path' => $this->fixture->data, 'storage' => $this->fixture->storageDirectory]));
        self::assertSame(303, $this->browser->post('/system/api/profiles', ['name' => 'threadcare', 'profile_wiki' => '1'])->status);
        $after = $store->find('threadcare');
        self::assertSame(['wiki'], $after?->profiles);
        self::assertSame($before?->secret, $after->secret);
        self::assertStringContainsString('api.client.changed', (string) file_get_contents($this->fixture->data . '/audit.log'));
    }

    public function testAMistakeMakesNoClient(): void
    {
        foreach ([['name' => 'x', 'url' => 'https://backup.example'], ['name' => 'x', 'profile_blog' => '1', 'url' => 'nonsense']] as $fields) {
            self::assertSame(303, $this->browser->post('/system/api/add', $fields)->status);
        }
        self::assertSame([], (new ApiClientStore($this->fixture->data . '/api-clients.json'))->all());
    }

    public function testTheListSaysWhoAskedAndWhy(): void
    {
        $name = $this->fixture->backup(['source' => 'request'])->base();
        (new ApiJobStore($this->fixture->data . '/api-jobs.json'))->change(static function (array &$jobs) use ($name): void {
            $jobs['j'] = new ApiJob('j', 'threadcare', 'blog', 'r', 'before update: <akismet>', ApiJob::DONE, 1, 1, backup: ['name' => $name], made: true);
        });

        $body = $this->browser->get('/profiles/blog?tab=backups')->body;

        self::assertStringContainsString('(on request)', $body);
        self::assertStringContainsString('threadcare: before update: &lt;akismet&gt;', $body);
    }

    public function testAWorkerThatARequestStartedNotesNoHeartbeat(): void
    {
        TriggerService::create($this->fixture->data)->work(static function (): void {
        }, heartbeat: false);
        self::assertFileDoesNotExist($this->fixture->data . '/heartbeat.json');
    }

    private function page(): string
    {
        return $this->browser->get('/system?tab=api')->body;
    }
}
