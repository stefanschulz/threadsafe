<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Build\BackupBuilder;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\BackupToolClient;
use ThreadSafe\Tests\Support\CliProcess;
use ThreadSafe\Web\AgentSignature;

/**
 * A backup on request (docs/PHASE19.md, work package 6): this test is the update companion. It signs its calls and talks to the service
 * `web` (Apache, 5 seconds and 64 MB), once with a worker and once in ticks, for a local profile (a directory and the database of the seeded
 * shop) and for a remote one (the agent of the backup tool on the seeded WordPress 7, which this test installs and pairs, and removes).
 */
#[Group('api')]
final class ApiStackTest extends IntegrationTestCase
{
    private const string SITE = '/shops/source/modules/threadsafe_fixture';

    private const string PLUGIN = '/wordpress7/wp-content/plugins/threadsafe-connector';

    private const string PATH = '/wp-content/plugins/threadsafe-connector/threadsafe-backup.php';

    private const string DIRECTORY = '/app/.cache/api';

    private const string KEY = 'api stack key 12345';

    private static string $pairingFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_dir('/web-data') || !is_dir('/web-storage') || !is_dir(self::SITE)) {
            self::markTestSkipped('The web service and the seeded shop are needed (docker compose --profile web).');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$pairingFile !== '') {
            exec('rm -rf ' . escapeshellarg(self::PLUGIN) . ' ' . escapeshellarg(self::DIRECTORY));
            self::$pairingFile = '';
        }
        parent::tearDownAfterClass();
    }

    /** @return iterable<string, array{string, string}> */
    public static function ways(): iterable
    {
        foreach (['local', 'remote'] as $where) {
            foreach (['worker', 'ticks'] as $mode) {
                yield "$where profile, $mode" => [$where, $mode];
            }
        }
    }

    #[DataProvider('ways')]
    public function testTheClientRequestsFollowsAndHoldsABackup(string $where, string $mode): void
    {
        if ($where === 'remote' && !is_file('/wordpress7/wp-includes/version.php')) {
            self::markTestSkipped('The seeded WordPress 7 is not mounted (tests/stack/seed-wordpress.sh).');
        }
        $secret = self::prepare($where, $mode);

        [$status, $answer] = self::call($secret, 'GET', '/api/profiles');
        self::assertSame(200, $status, $answer['raw']);
        self::assertSame($where, $answer['profiles'][0]['id'] ?? null);
        self::assertNull($answer['profiles'][0]['lastBackup'] ?? null);
        self::assertSame(404, self::call(str_repeat('0', 64), 'GET', '/api/profiles')[0], 'a wrong secret finds nothing');

        $request = ['profile' => $where, 'requestId' => 'update-1', 'reason' => 'before update: akismet'];
        [$status, $job] = self::call($secret, 'POST', '/api/request', $request);
        self::assertSame(200, $status, $job['raw']);
        self::assertContains($job['state'], ['queued', 'running'], $job['raw']);
        self::assertSame($job['job'], self::call($secret, 'POST', '/api/request', $request)[1]['job'], 'the same requestId is the same job');

        $polls = 0;
        while (in_array($job['state'], ['queued', 'running'], true) && $polls < 400) {
            sleep($mode === 'worker' ? 2 : 0);
            [$status, $job] = self::call($secret, 'GET', '/api/status?job=' . $job['job']);
            self::assertSame(200, $status, $job['raw']);
            ++$polls;
        }
        self::assertSame('done', $job['state'], $job['raw']);
        $backup = $job['backup']['name'];
        $sidecar = "/web-storage/$where/$backup.json";
        self::assertFileExists($sidecar);
        self::assertSame('request', json_decode((string) file_get_contents($sidecar), true)['source'] ?? null);
        self::assertFileDoesNotExist('/web-data/heartbeat.json', 'no call of the client looks like a working crontab');

        [$status, $held] = self::call($secret, 'POST', '/api/hold', ['profile' => $where, 'backup' => $backup]);
        self::assertSame(200, $status, $held['raw']);
        self::assertTrue($held['pinned']);
        self::assertTrue(json_decode((string) file_get_contents($sidecar), true)['pinned'] ?? false);
        self::assertFalse(self::call($secret, 'POST', '/api/release', ['profile' => $where, 'backup' => $backup])[1]['pinned']);

        [, $again] = self::call($secret, 'POST', '/api/request', ['requestId' => 'update-2', 'maxAge' => 3600] + $request);
        self::assertSame(['done', $backup], [$again['state'], $again['backup']['name'] ?? null], 'a recent backup answers: ' . $again['raw']);
    }

    /** An empty data directory and storage of the service `web`, the profile and a client of it; returns the secret. */
    private static function prepare(string $where, string $mode): string
    {
        exec('find /web-data /web-storage -mindepth 1 -delete 2>&1', $ignored, $code);
        self::assertSame(0, $code, 'the volumes of the web service can be emptied');
        if ($where === 'local') {
            (new ProfileStore('/web-data/profiles'))->save(SiteProfile::fromArray([
                'id' => 'local', 'name' => 'Local', 'type' => 'generic', 'path' => self::SITE, 'storage' => '/srv/storage/local',
                'database' => ['host' => 'db', 'port' => 3306, 'name' => 'prestashop', 'user' => 'prestashop', 'password' => getenv('DB_PASSWORD') ?: 'prestashop', 'prefix' => 'ps_', 'driver' => 'auto'],
            ]));
        } else {
            // the storage path is the one the web service sees
            self::threadsafe(['profile', 'add', 'remote', '--pairing-file=' . self::agent(), '--storage=/srv/storage/remote', '--plain-http', '--name=Remote', '--no-test']);
        }
        self::threadsafe(['admin', 'set', 'cron.mode', $mode]);
        self::threadsafe(['api', 'client', 'add', 'companion', '--profile=' . $where, '--url=http://web/']);
        exec('chown -R www-data:www-data /web-data /web-storage 2>&1', $ignored, $code);
        self::assertSame(0, $code);
        $client = (new ApiClientStore('/web-data/api-clients.json'))->find('companion');

        return $client->secret ?? self::fail('no client');
    }

    /** Puts the backup tool on WordPress 7, pairs its agent through the wizard and switches it on; once. */
    private static function agent(): string
    {
        if (self::$pairingFile !== '') {
            return self::$pairingFile;
        }
        exec('rm -rf ' . escapeshellarg(self::PLUGIN) . ' ' . escapeshellarg(self::DIRECTORY));
        mkdir(self::DIRECTORY, 0777, true);
        mkdir(self::PLUGIN, 0755, true);
        exec('chown www-data:www-data ' . escapeshellarg(self::PLUGIN));
        (new BackupBuilder(dirname(__DIR__, 2)))->build(self::PLUGIN . '/threadsafe-backup.php');
        file_put_contents(self::PLUGIN . '/threadsafe-backup-key.php', "<?php return '" . self::KEY . "';");
        chmod(self::PLUGIN . '/threadsafe-backup.php', 0644);
        chmod(self::PLUGIN . '/threadsafe-backup-key.php', 0644);
        exec('age-keygen 2>/dev/null | age-keygen -y 2>&1', $public, $code);
        self::assertSame(0, $code);

        $browser = new BackupToolClient('http://wordpress7', self::PATH);
        $plain = str_contains($browser->request('GET')['body'], 'name="plain"') ? ['plain' => '1'] : [];
        self::assertSame(303, $browser->request('POST', '', ['action' => 'login', 'key' => self::KEY] + $plain)['status']);
        $browser->go('GET', '?step=site');
        $browser->go('POST', '', ['action' => 'save-site', 'root' => '/var/www/html', 'type' => 'auto']);
        $browser->go('POST', '', ['action' => 'save-options', 'mode' => 'recipient', 'recipient' => trim(end($public) ?: ''), 'partMb' => '5', 'exclude' => '', 'note' => 'api stack test', 'storage' => '']);
        $paired = $browser->go('POST', '', ['action' => 'agent-pair', 'agent_id' => 'remote', 'agent_url' => 'http://wordpress7' . self::PATH, 'agent_allow' => '', 'agent_keep' => '1', 'agent_plain' => '1']);
        if (preg_match('~<code>(ts1:[A-Za-z0-9_-]+)</code>~', $paired['body'], $m) !== 1) {
            self::fail('no pairing string');
        }
        self::assertStringContainsString('The agent is on', $browser->go('POST', '', ['action' => 'agent-on'])['body']);
        file_put_contents(self::DIRECTORY . '/pairing.txt', $m[1] . "\n");
        chmod(self::DIRECTORY . '/pairing.txt', 0600);

        return self::$pairingFile = self::DIRECTORY . '/pairing.txt';
    }

    /** @param list<string> $arguments */
    private static function threadsafe(array $arguments): void
    {
        putenv('THREADSAFE_DATA=/web-data');
        try {
            [$code, $out, $err] = CliProcess::run($arguments, 120);
        } finally {
            putenv('THREADSAFE_DATA');
        }
        self::assertSame(0, $code, $out . $err);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>} the status and the decoded answer, with the text under "raw"
     */
    private static function call(string $secret, string $method, string $uri, ?array $body = null): array
    {
        $content = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
        $headers = ['Connection: close', 'X-ThreadSafe-Client: companion', 'Content-Type: application/json'];
        foreach (AgentSignature::headers($secret, $method, $uri, $content) as $name => $value) {
            $headers[] = "$name: $value";
        }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content, 'ignore_errors' => true, 'timeout' => 30]]);
        $raw = (string) file_get_contents('http://web' . $uri, false, $context);
        $line = http_get_last_response_headers()[0] ?? '';
        $decoded = json_decode($raw, true);

        return [(int) (explode(' ', $line)[1] ?? 0), (is_array($decoded) ? $decoded : []) + ['raw' => $raw, 'state' => null]];
    }
}
