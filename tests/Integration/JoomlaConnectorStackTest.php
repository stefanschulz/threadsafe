<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use ThreadSafe\Build\BackupBuilder;
use ThreadSafe\Build\ConnectorBuilder;
use ThreadSafe\Crypto\AgeKeys;
use ThreadSafe\Tests\Support\CliProcess;
use ThreadSafe\Tests\Support\JoomlaClient;
use ThreadSafe\Web\AgentPairing;
use ThreadSafe\Web\AgentPlugin;
use ThreadSafe\Web\AgentSignature;

/**
 * The Joomla component `com_threadsafeconnector` (docs/PHASE17.md 5, work package 5) in a real Joomla 6 on PHP 8.4 behind a real Apache with limits of 5 s
 * and 64 MB: the ZIP is installed with the extension installer of Joomla (as `extension:install` does it), the page is used through a logged-in browser
 * (settings, pairing, the switch), the central side makes a backup through the agent, and the component is switched off and on, updated and removed while
 * the pairing and the archives are watched. A Joomla 5.4 on PHP 8.3 (the floor of Joomla 5 has no PHP 8.4 image) must answer nothing at the door. The sites
 * are the services `joomlaconnector6` and `joomlaconnector5` (tests/stack/seed-joomla-connector.sh); the volume of the first is mounted at /var/www/html
 * in this container, so that the paths in the pointer are the paths that Apache uses.
 *
 * The tests depend on each other, in file order.
 */
#[Group('connector-joomla')]
final class JoomlaConnectorStackTest extends IntegrationTestCase
{
    private const string SITE = '/var/www/html';

    private const string SITE5 = '/joomlaconnector5';

    private const string COMPONENT = self::SITE . '/components/com_threadsafeconnector';

    private const string POINTER = self::SITE . '/tmp/threadsafe-agent.php';

    private const string PATH = '/components/com_threadsafeconnector/agent.php';

    private const string HOST = 'http://joomlaconnector6';

    private const string DIRECTORY = '/app/.cache/connector-joomla';

    private const string PROFILE = 'jc';

    private static string $public = '';

    private static string $secret = '';

    private static string $pairingFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_file(self::SITE . '/configuration.php') || !is_dir(self::SITE5)) {
            self::markTestSkipped('The Joomla sites of the component are not mounted (tests/stack/seed-joomla-connector.sh, and run.sh mounts the volume at ' . self::SITE . ').');
        }
        if (self::shell('command -v age-keygen && command -v runuser && command -v unzip')[0] !== 0) {
            self::markTestSkipped('age-keygen, runuser and unzip are needed (the tools image has them).');
        }
    }

    /** @return array{int, string} */
    private static function shell(string $command): array
    {
        exec($command . ' 2>&1', $lines, $code);

        return [$code, implode("\n", $lines)];
    }

    /**
     * The console of Joomla as the user of the web server, so that what it writes is what Apache can write over.
     *
     * @return array{int, string}
     */
    private static function console(string $arguments, string $input = ''): array
    {
        return self::shell('cd ' . self::SITE . ' && ' . ($input === '' ? '' : 'printf ' . escapeshellarg($input) . ' | ') . 'runuser -u www-data -- env HOME=/tmp php -d memory_limit=-1 cli/joomla.php ' . $arguments);
    }

    private static function centralData(): string
    {
        return self::DIRECTORY . '/central/data';
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private static function cli(array $arguments): array
    {
        putenv('THREADSAFE_DATA=' . self::centralData());
        try {
            return CliProcess::run($arguments, 900);
        } finally {
            putenv('THREADSAFE_DATA');
        }
    }

    /** @return array{int, string} status and body of a signed request to the agent, as the central side makes it */
    private static function signed(string $query, ?string $secret = null): array
    {
        $uri = self::PATH . '?' . $query;
        $headers = ['Connection: close'];
        foreach (AgentSignature::headers($secret ?? self::$secret, 'GET', $uri) as $name => $value) {
            $headers[] = "$name: $value";
        }
        $context = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
        $body = (string) @file_get_contents(self::HOST . $uri, false, $context);
        preg_match('~^HTTP/\S+ (\d+)~', (string) ($http_response_header[0] ?? ''), $m);

        return [(int) ($m[1] ?? 0), $body];
    }

    /** @return array{int, string} the status line and the body of an unsigned request for a path of a site */
    private static function plain(string $host, string $path): array
    {
        $body = (string) @file_get_contents($host . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]));
        preg_match('~ (\d{3})~', (string) ($http_response_header[0] ?? ''), $m);

        return [(int) ($m[1] ?? 0), $body];
    }

    /** @return array<string, mixed> */
    private static function pointer(): array
    {
        $text = (string) @file_get_contents(self::POINTER);
        $data = json_decode(substr($text, strlen(AgentPlugin::POINTER_PREFIX)), true);

        return is_array($data) ? $data : [];
    }

    private static function found(string $pattern, string $text): string
    {
        if (preg_match($pattern, $text, $m) !== 1) {
            self::fail("Nothing on the page matches $pattern");
        }

        return html_entity_decode($m[1]);
    }

    /** Builds the ZIP of the component as the release does. */
    private static function buildPackage(string $version): string
    {
        $tool = self::DIRECTORY . '/tool/threadsafe-backup.php';
        @mkdir(dirname($tool), 0777, true);
        (new BackupBuilder(dirname(__DIR__, 2), $version))->build($tool);
        $zip = self::DIRECTORY . '/' . ConnectorBuilder::packageName($version, 'joomla');
        (new ConnectorBuilder(dirname(__DIR__, 2), 'joomla'))->write($zip, $tool, $version, time());
        chmod($zip, 0644);

        return $zip;
    }

    /** Removes what an earlier run left: the extension of Joomla, its files, the pointer and the workspaces. */
    private static function removeLeftOvers(): void
    {
        [, $list] = self::console('extension:list');
        if (preg_match('~ThreadSafe Connector\s+(\d+)~', $list, $m) === 1) {
            self::console('extension:remove ' . $m[1], "yes\n");
        }
        self::shell('rm -rf ' . escapeshellarg(self::COMPONENT) . ' ' . escapeshellarg(self::SITE . '/administrator/components/com_threadsafeconnector') . ' ' . escapeshellarg(self::POINTER) . ' ' . escapeshellarg(self::SITE . '/tmp') . '/threadsafe-*');
    }

    private static function admin(): JoomlaClient
    {
        $client = new JoomlaClient(self::HOST);
        self::assertTrue($client->login('admin', 'Connector-Pass-1234'), 'the administrator can log in');

        return $client;
    }

    private static function pageUrl(): string
    {
        return '/administrator/index.php?option=com_threadsafeconnector';
    }

    // ------------------------------------------------------------------------------------------------- install and set up

    public function testTheComponentIsInstalledFromItsZipAndSwitchesTheDoorOn(): void
    {
        self::removeLeftOvers();
        self::shell('rm -rf ' . escapeshellarg(self::DIRECTORY));
        mkdir(self::DIRECTORY . '/central', 0777, true);
        chmod(self::DIRECTORY, 0777);   // the installer of Joomla unpacks next to the ZIP, as the user of the web server
        self::shell('rm -rf ' . escapeshellarg(self::COMPONENT) . ' ' . escapeshellarg(self::POINTER) . ' ' . escapeshellarg(self::SITE . '/tmp') . '/threadsafe-*');
        $zip = self::buildPackage('1.4.0-stack.1');

        [$code, $out] = self::console('extension:install --path=' . escapeshellarg($zip));

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('installed successfully', $out);
        self::assertFileExists(self::COMPONENT . '/threadsafe-backup.php');
        self::assertFileExists(self::COMPONENT . '/agent.php');
        self::assertSame('www-data', trim(self::shell('stat -c %U ' . escapeshellarg(self::COMPONENT . '/agent.php'))[1]), 'the web server unpacked it');
        self::assertStringContainsString('<version>1.4.0-stack.1</version>', (string) file_get_contents(self::SITE . '/administrator/components/com_threadsafeconnector/com_threadsafeconnector.xml'));

        $pointer = self::pointer();
        self::assertTrue($pointer['on'] ?? false, 'installing switches the door on');
        self::assertMatchesRegularExpression('~^' . self::SITE . '/tmp/threadsafe-[0-9a-f]{16}$~', $pointer['workspace'] ?? '');
        self::assertSame(0600, fileperms(self::POINTER) & 0777);
        self::assertDirectoryExists($pointer['workspace']);
        [$status, $body] = self::signed('api=status', str_repeat('0', 64));
        self::assertSame([404, "Not found.\n"], [$status, $body], 'a door that is on but not paired answers like a file that is not there');
    }

    public function testThePageSetsTheKeyPairsTheAgentAndSwitchesItOn(): void
    {
        [$code, $out] = self::shell('age-keygen -o ' . escapeshellarg(self::DIRECTORY . '/key.txt'));
        self::assertSame(0, $code, $out);
        chmod(self::DIRECTORY . '/key.txt', 0600);
        self::$public = trim(self::shell('age-keygen -y ' . escapeshellarg(self::DIRECTORY . '/key.txt'))[1]);
        self::assertTrue(AgeKeys::isRecipient(self::$public));

        $admin = self::admin();
        $url = self::pageUrl();
        $page = $admin->get($url);
        self::assertSame(200, $page['status'], substr($page['body'], 0, 500));
        self::assertStringContainsString('name="recipients"', $page['body'], mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~<script.*?</script>|<style.*?</style>~s', '', (string) strstr($page['body'], 'class="tsc"'))))), 0, 1500));
        self::assertStringNotContainsString('Fatal error', $page['body']);
        $csrf = self::found('~name="csrf" value="([^"]+)"~', $page['body']);

        $refused = $admin->post($url, ['action' => 'connector-save', 'csrf' => $csrf, 'recipients' => '', 'exclude' => '', 'part_size' => '']);
        self::assertStringContainsString('Paste at least one public key', $refused['body'], 'nothing is stored without a key');
        $wrong = $admin->post($url, ['action' => 'connector-save', 'csrf' => 'forged', 'recipients' => self::$public]);
        self::assertStringContainsString('The form has expired', $wrong['body'], 'a form without its token does nothing');

        $saved = $admin->post($url, ['action' => 'connector-save', 'csrf' => $csrf, 'recipients' => self::$public, 'exclude' => "/images/video/\n", 'part_size' => '50M']);
        self::assertStringContainsString('Saved.', $saved['body'], substr(strip_tags($saved['body']), 0, 800));
        $paired = $admin->post($url, ['action' => 'agent-pair', 'csrf' => $csrf, 'agent_id' => self::PROFILE, 'agent_url' => 'http://joomlaconnector6' . self::PATH, 'agent_allow' => '', 'agent_keep' => '1', 'agent_plain' => '1']);
        $string = self::found('~<code>(ts1:[A-Za-z0-9_-]+)</code>~', $paired['body']);
        $decoded = AgentPairing::decode($string);
        self::assertSame(self::PROFILE, $decoded['profile']);
        self::$secret = $decoded['secret'];
        self::$pairingFile = self::DIRECTORY . '/pairing.txt';
        file_put_contents(self::$pairingFile, $string . "\n");
        chmod(self::$pairingFile, 0600);
        self::assertStringNotContainsString(self::$secret, $admin->get($url)['body'], 'the string is shown once');

        self::assertSame(404, self::signed('api=status')[0], 'paired but off');
        $on = $admin->post($url, ['action' => 'agent-on', 'csrf' => $csrf]);
        self::assertStringContainsString('The agent is on', $on['body']);
        [$status, $body] = self::signed('api=status');
        self::assertSame(200, $status, $body);
        $answer = json_decode($body, true);
        self::assertSame(['id' => self::PROFILE, 'ready' => true], $answer['profile']);
        self::assertSame(5, $answer['limits']['max_execution_time']);
        self::assertSame('64M', $answer['limits']['memory_limit']);
        self::assertStringContainsString('Can the central ThreadSafe reach the door of the agent?', $admin->get($url)['body']);
    }

    public function testTheHintForARefusedDoorNamesTheSecurityExtensionThatTheSiteHas(): void
    {
        $htaccess = self::SITE . '/.htaccess';
        $before = is_file($htaccess) ? (string) file_get_contents($htaccess) : null;
        try {
            $plain = self::admin()->get(self::pageUrl())['body'];
            self::assertStringContainsString('No security extension was found', $plain, 'a site without one gets the general hint');
            self::assertStringNotContainsString('HTProtect is installed', $plain);

            file_put_contents($htaccess, ($before ?? '') . "\n# BEGIN HTProtect\n# END HTProtect\n");
            $page = self::admin()->get(self::pageUrl())['body'];
            self::assertStringContainsString('HTProtect is installed', $page, 'the name in the .htaccess is found');
            self::assertStringContainsString('Allow individual files directly', $page);
            self::assertStringContainsString('components/com_threadsafeconnector/agent.php', $page);
            self::assertStringNotContainsString('Admin Tools is installed', $page);
        } finally {
            if ($before === null) {
                @unlink($htaccess);
            } else {
                file_put_contents($htaccess, $before);
            }
        }
    }

    public function testThePageIsNotForAStrangerAndTheWebServerHandsOutNothingButTheDoor(): void
    {
        $stranger = $this->fetchWithoutLogin();
        self::assertStringNotContainsString('name="recipients"', $stranger, 'the page needs a login');

        $workspace = (string) (self::pointer()['workspace'] ?? '');
        foreach (['/', '/.htaccess'] as $suffix) {
            self::assertNotSame(200, self::plain(self::HOST, '/tmp/' . basename($workspace) . $suffix)[0], $suffix . ' of the workspace must not be served');
        }
        [$status, $body] = self::plain(self::HOST, '/tmp/threadsafe-agent.php');
        self::assertSame('', trim($body), 'the pointer prints nothing when it is fetched (' . $status . ')');
        foreach (['/administrator/components/com_threadsafeconnector/includes/connector.php', '/administrator/components/com_threadsafeconnector/includes/page.php'] as $path) {
            self::assertSame('', trim(self::plain(self::HOST, $path)[1]), $path . ' must print nothing when it is fetched');
        }
        [$status, $body] = self::plain(self::HOST, '/components/com_threadsafeconnector/threadsafe-backup.php');
        self::assertSame(403, $status, 'the tool is closed by the .htaccess of the component, which Apache reads (docs/PHASE17.md 3.2)');
        self::assertSame('Not found.', trim(self::plain(self::HOST, self::PATH)[1]), 'no api request: no page of the tool');
    }

    private function fetchWithoutLogin(): string
    {
        return (string) @file_get_contents(self::HOST . self::pageUrl(), false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]));
    }

    // ------------------------------------------------------------------------------------------------- a backup through the component

    public function testTheCentralSideBacksTheSiteUpThroughTheComponentAndNoneOfTheDoorIsInIt(): void
    {
        [$code, $out, $err] = self::cli(['profile', 'add', self::PROFILE, '--pairing-file=' . self::$pairingFile, '--storage=' . self::DIRECTORY . '/central/storage', '--plain-http', '--name=Component site', '--no-test']);
        self::assertSame(0, $code, $out . $err);
        [$code, $out, $err] = self::cli(['profile', 'test', self::PROFILE]);
        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('The profile can be backed up.', $out);
        [$code, $out, $err] = self::cli(['backup', self::PROFILE]);
        self::assertSame(0, $code, $out . $err);
        [$code, $out, $err] = self::cli(['verify', self::PROFILE, '--identity-file=' . self::DIRECTORY . '/key.txt']);
        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('is intact', $out);

        $storage = self::DIRECTORY . '/central/storage';
        self::assertCount(1, glob($storage . '/*.json') ?: [], 'one backup, one sidecar file');
        $listing = '';
        foreach (glob($storage . '/*.zip.age') ?: [] as $part) {
            [$code, $out] = self::shell('age -d -i ' . escapeshellarg(self::DIRECTORY . '/key.txt') . ' ' . escapeshellarg($part) . ' > ' . escapeshellarg(self::DIRECTORY . '/part.zip'));
            self::assertSame(0, $code, $out);
            $listing .= self::shell('unzip -Z1 ' . escapeshellarg(self::DIRECTORY . '/part.zip'))[1] . "\n";
        }
        @unlink(self::DIRECTORY . '/part.zip');
        self::assertStringContainsString('files/configuration.php', $listing, 'the site is in it');
        foreach (['tmp/threadsafe-agent.php', 'com_threadsafeconnector/agent.php', 'com_threadsafeconnector/threadsafe-backup.php', '.threadsafe-backup', 'tmp/threadsafe-'] as $never) {
            self::assertStringNotContainsString($never, $listing, "$never must not travel into a copy of the site");
        }
        self::assertStringContainsString('administrator/components/com_threadsafeconnector/threadsafeconnector.php', $listing, 'the inert rest of the component is part of the site');
    }

    // ------------------------------------------------------------------------------------------------- off and on, update, remove

    public function testSwitchingTheAgentOffAnswersNothingAndOnFindsThePairingAgain(): void
    {
        $admin = self::admin();
        $csrf = self::found('~name="csrf" value="([^"]+)"~', $admin->get(self::pageUrl())['body']);

        $admin->post(self::pageUrl(), ['action' => 'agent-off', 'csrf' => $csrf]);
        self::assertTrue(self::pointer()['on'] ?? false, 'the switch of the agent is its own; the pointer says that the component is installed');
        self::assertSame(404, self::signed('api=status')[0]);

        $admin->post(self::pageUrl(), ['action' => 'agent-on', 'csrf' => $csrf]);
        self::assertSame(200, self::signed('api=status')[0], 'the same pairing works again');
    }

    public function testAnUpdateOfTheComponentKeepsThePairingAndTheArchives(): void
    {
        $workspace = (string) (self::pointer()['workspace'] ?? '');
        $archives = array_map('basename', glob($workspace . '/storage-*/*') ?: []);
        $zip = self::buildPackage('1.4.0-stack.2');

        [$code, $out] = self::console('extension:install --path=' . escapeshellarg($zip));

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('<version>1.4.0-stack.2</version>', (string) file_get_contents(self::SITE . '/administrator/components/com_threadsafeconnector/com_threadsafeconnector.xml'));
        self::assertSame($workspace, self::pointer()['workspace'] ?? '', 'the workspace is where it was');
        self::assertTrue(self::pointer()['on'] ?? false, 'the door stays on');
        self::assertSame($archives, array_map('basename', glob($workspace . '/storage-*/*') ?: []), 'the archives are still there');
        [$status, $body] = self::signed('api=status');
        self::assertSame(200, $status, 'the pairing survived the update: ' . $body);
        $admin = self::admin();
        self::assertStringContainsString('Paired with the profile ' . self::PROFILE, strip_tags($admin->get(self::pageUrl())['body']));
    }

    public function testRemovingTheComponentRemovesThePointerAndThePairingButLeavesTheArchives(): void
    {
        $workspace = (string) (self::pointer()['workspace'] ?? '');
        $archives = glob($workspace . '/storage-*/*.zip.age') ?: [];
        [, $list] = self::console('extension:list');
        self::assertSame(1, preg_match('~ThreadSafe Connector\s+(\d+)~', $list, $m), $list);

        [$code, $out] = self::console('extension:remove ' . ($m[1] ?? ''), "yes\n");
        self::assertSame(0, $code, $out);

        self::assertFileDoesNotExist(self::POINTER);
        self::assertSame([], glob($workspace . '/data-*') ?: [], 'the pairing and the state are gone');
        self::assertSame($archives, glob($workspace . '/storage-*/*.zip.age') ?: [], 'the archives stay (the box was not ticked)');
        self::assertNotSame(200, self::signed('api=status')[0]);
        self::shell('rm -rf ' . escapeshellarg($workspace) . ' ' . escapeshellarg(self::COMPONENT));
    }

    // ------------------------------------------------------------------------------------------------- PHP 8.3

    public function testOnPhp83TheDoorAnswersNothingEvenWithAPointerThatIsOn(): void
    {
        $zip = self::buildPackage('1.4.0-stack.3');
        $unpacked = self::DIRECTORY . '/php83';
        self::shell('rm -rf ' . escapeshellarg($unpacked));
        mkdir($unpacked, 0755, true);
        self::assertSame(0, self::shell('unzip -q -o -d ' . escapeshellarg($unpacked) . ' ' . escapeshellarg($zip))[0]);
        $component = self::SITE5 . '/components/com_threadsafeconnector';
        @mkdir($component, 0777, true);
        foreach (['agent.php', 'threadsafe-backup.php'] as $file) {
            copy($unpacked . '/site/' . $file, $component . '/' . $file);
        }
        $workspace = self::SITE5 . '/tmp/threadsafe-0123456789abcdef';
        @mkdir($workspace, 0777, true);
        file_put_contents(self::SITE5 . '/tmp/threadsafe-agent.php', AgentPlugin::pointerSource('/var/www/html/tmp/threadsafe-0123456789abcdef'));
        chmod(self::SITE5 . '/tmp/threadsafe-agent.php', 0600);

        $uri = self::PATH . '?api=status';
        $headers = ['Connection: close'];
        foreach (AgentSignature::headers(str_repeat('a', 64), 'GET', $uri) as $name => $value) {
            $headers[] = "$name: $value";
        }
        $context = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
        $body = (string) @file_get_contents('http://joomlaconnector5' . $uri, false, $context);
        preg_match('~^HTTP/\S+ (\d+)~', (string) ($http_response_header[0] ?? ''), $m);

        self::assertSame([404, 'Not found.'], [(int) ($m[1] ?? 0), trim($body)], 'PHP 8.3 is below what the tool needs: the door says nothing');
        self::shell('rm -rf ' . escapeshellarg($component) . ' ' . escapeshellarg(self::SITE5 . '/tmp/threadsafe-agent.php') . ' ' . escapeshellarg($workspace) . ' ' . escapeshellarg($unpacked));
    }
}
