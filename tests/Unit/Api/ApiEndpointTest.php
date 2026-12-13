<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Admin\Kernel;
use ThreadSafe\Api\ApiClient;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiEndpoint;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Web\AgentSignature;
use ThreadSafe\Web\Request;
use ThreadSafe\Web\Response;

/**
 * The calls of the API through the kernel: who is answered, and what `profiles` says.
 */
final class ApiEndpointTest extends TestCase
{
    use TempDirectory;

    private const int NOW = 1_800_000_000;

    private BackupFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new BackupFixture($this->tempDirectory());
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function client(bool $plain = false): ApiClient
    {
        return (new ApiClientStore($this->fixture->data . '/api-clients.json'))->add('threadcare', ['blog', 'gone'], '', $plain);
    }

    /**
     * @param array<string, string>|null $headers null: signed by the client
     */
    private function call(ApiClient $client, string $route = '/api/profiles', string $method = 'GET', ?array $headers = null, bool $https = true, int $time = self::NOW): Response
    {
        $headers ??= [ApiEndpoint::HEADER_CLIENT => $client->name] + AgentSignature::headers($client->secret, $method, $route, '', $time);

        return (new Kernel($this->fixture->data, '', static fn (): int => self::NOW))->handle(new Request(
            method: $method,
            https: $https,
            remoteAddress: '192.0.2.7',
            path: $route,
            headers: array_change_key_case($headers),
            uri: $route,
        ));
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode($response->body, true);
        self::assertIsArray($data, $response->body);

        return $data;
    }

    public function testTheClientIsToldItsProfilesAndTheLastUsableBackup(): void
    {
        $client = $this->client();

        $response = $this->call($client);

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('no-store', substr((string) $response->header('Cache-Control'), 0, 8));
        self::assertSame(['api' => 1, 'profiles' => [['id' => 'blog', 'name' => 'blog', 'site' => $this->fixture->site, 'lastBackup' => null]]], $this->json($response), 'a profile that is gone is left out');

        $name = $this->fixture->backup();
        $last = $this->json($this->call($client))['profiles'][0]['lastBackup'];
        self::assertSame($name->base(), $last['name']);
        self::assertSame($name->time->getTimestamp(), strtotime($last['time']));
        self::assertContains($last['status'], ['ok', 'ok-with-warnings', 'unverified']);
        self::assertStringNotContainsString($client->secret, $response->body);
    }

    public function testARemoteProfileNamesTheAddressOfItsSite(): void
    {
        $this->fixture->profiles->save(SiteProfile::fromArray([
            'id' => 'gone',
            'storage' => $this->fixture->storageDirectory,
            'remote' => ['url' => 'https://host.example/threadsafe-backup.php', 'secret' => str_repeat('a', 64)],
        ]));

        $response = $this->call($this->client());

        self::assertSame('https://host.example/threadsafe-backup.php', $this->json($response)['profiles'][1]['site']);
        self::assertStringNotContainsString(str_repeat('a', 64), $response->body);
    }

    public function testAStrangerGetsWhatAnAddressThatDoesNotExistGets(): void
    {
        $client = $this->client();
        $nothing = $this->call($client, '/api/nothing', 'GET', []);
        self::assertSame(404, $nothing->status);
        self::assertStringContainsString('There is nothing here', $nothing->body);

        $signed = AgentSignature::headers($client->secret, 'GET', '/api/profiles', '', self::NOW);
        foreach ([
            'no headers' => [],
            'no client' => $signed,
            'an unknown client' => [ApiEndpoint::HEADER_CLIENT => 'other'] + $signed,
            'a wrong secret' => [ApiEndpoint::HEADER_CLIENT => 'threadcare'] + AgentSignature::headers(str_repeat('0', 64), 'GET', '/api/profiles', '', self::NOW),
        ] as $what => $headers) {
            $response = $this->call($client, headers: $headers);
            self::assertSame($nothing->status, $response->status, $what);
            self::assertSame($nothing->body, $response->body, $what);
        }
        for ($i = 0; $i < 10; $i++) {
            $this->call($client, headers: []);
        }
        self::assertSame(200, $this->call($client)->status, 'and nothing they sent makes the client wait');
    }

    public function testWithoutAClientThereIsNoSuchAddress(): void
    {
        $client = $this->client();
        (new ApiClientStore($this->fixture->data . '/api-clients.json'))->remove('threadcare');

        self::assertSame(404, $this->call($client)->status);
    }

    public function testASignedRequestIsToldWhatIsWrongWithIt(): void
    {
        $client = $this->client();

        $late = $this->call($client, time: self::NOW - AgentSignature::WINDOW - 1);
        self::assertSame([403, 'clock'], [$late->status, $this->json($late)['error']]);

        $headers = [ApiEndpoint::HEADER_CLIENT => 'threadcare'] + AgentSignature::headers($client->secret, 'GET', '/api/profiles', '', self::NOW);
        self::assertSame(200, $this->call($client, headers: $headers)->status);
        $again = $this->call($client, headers: $headers);
        self::assertSame([403, 'replay'], [$again->status, $this->json($again)['error']]);

        self::assertSame(404, $this->call($client, '/api/nothing')->status);
        self::assertSame('unknown', $this->json($this->call($client, '/api/nothing'))['error']);
        self::assertSame(405, $this->call($client, method: 'POST')->status);
    }

    public function testPlainHttpIsAnsweredOnlyToAClientThatWasMadeForIt(): void
    {
        $client = $this->client();
        self::assertSame(404, $this->call($client, https: false)->status);

        $store = new ApiClientStore($this->fixture->data . '/api-clients.json');
        $store->remove('threadcare');
        self::assertSame(200, $this->call($this->client(plain: true), https: false)->status);
    }

    public function testADamagedFileOfClientsSaysNothingToAStranger(): void
    {
        $client = $this->client();
        file_put_contents($this->fixture->data . '/api-clients.json', 'nonsense');
        $log = $this->tempDirectory() . '/php.log';
        $before = (string) ini_set('error_log', $log);
        try {
            self::assertSame(404, $this->call($client)->status);
        } finally {
            ini_set('error_log', $before);
        }
        self::assertStringContainsString('not valid JSON', (string) file_get_contents($log), 'the host is told why');
    }
}
