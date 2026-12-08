<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use ThreadSafe\Build\RestoreBuilder;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Tests\Support\CliProcess;
use ThreadSafe\Tests\Support\JoomlaClient;
use ThreadSafe\Tests\Support\OathtoolOracle;
use ThreadSafe\Tests\Support\Stack;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Tests\Support\WebWizard;
use ThreadSafe\Tests\Support\WizardJourney;

/**
 * Phase 18 on the real thing (docs/PHASE18.md, work package 4): the seeded Joomla 6 of the stack has two accounts with a passkey as their second
 * factor, saved through Joomla's own MfaTable (tests/stack/seed-joomla-passkeys.sh): "pk-totp" also has TOTP, "pk-codes" only the emergency codes
 * that come with the passkey; and one passkey of the passwordless login. The site is backed up and restored onto another host, by the command with
 * the passkeys of "pk-totp" removed, and through the wizard with those of "pk-codes" removed. The report names the accounts, the wizard shows it in
 * the box "Before you log in", and the account whose passkeys are gone logs in on the copy: "pk-totp" with its password and a TOTP code made by
 * `oathtool`. An account whose passkeys stay is asked for its second factor after the password and is not logged in.
 *
 * It wipes the target stack, as JoomlaStackTest does, and runs after it (phase 6b of tests/stack/run.sh).
 */
#[Group('joomla-passkeys')]
final class JoomlaPasskeyStackTest extends IntegrationTestCase
{
    use TempDirectory;

    private const string SITE = '/joomla6';

    private const string TARGET = '/shops/target';

    private const string DATABASE = 'joomla_target';

    /** The throw-away password and TOTP key of the accounts, as tests/stack/seed-joomla-passkeys.sh sets them. */
    private const string PASSWORD = 'Passkey-Pass-12345';

    private const string TOTP = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** Another host name: a passkey belongs to the name, so a port alone (the stack serves the source on localhost:8196) would change nothing. */
    private const string TO = 'copy.example';

    private const string KEY = 'a long secret from the passkey test';

    protected function setUp(): void
    {
        if (!is_file(self::SITE . '/.threadsafe-passkeys-seeded') || !is_dir(self::TARGET)) {
            self::markTestSkipped('The Joomla 6 site has no passkey accounts (tests/stack/seed-joomla-passkeys.sh) or the target is missing.');
        }
        if (!OathtoolOracle::available()) {
            self::markTestSkipped('oathtool is not installed.');
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheCommandReportsThePasskeysAndTheAccountWhosePasskeysAreRemovedLogsInWithItsPasswordAndTotp(): void
    {
        [$base, $archive] = $this->backUp();
        $this->emptyTarget();
        file_put_contents($base . '/db-password', self::password() . "\n");

        putenv('THREADSAFE_DATA=' . $base . '/data');
        try {
            [$code, $stdout, $stderr] = CliProcess::run([
                'restore', $archive, '--root=' . self::TARGET, '--to=' . self::TO,
                '--db-host=target-db', '--db-name=' . self::DATABASE, '--db-user=root', '--db-password-file=' . $base . '/db-password',
                '--db-driver=pdo', '--server-path=/var/www/html', '--self-test-url=' . Stack::TARGET_URL,
                '--mfa-reset=pk-totp', '--yes',
            ], 1800);
        } finally {
            putenv('THREADSAFE_DATA');
        }
        self::assertSame(0, $code, $stderr . $stdout);
        $output = (string) preg_replace('/\s+/', ' ', $stdout);
        self::assertStringContainsString('1 account uses a passkey as a second factor', $output, 'the account whose passkeys are removed is not reported');
        self::assertStringContainsString('"pk-codes": only emergency codes', $output);
        self::assertStringNotContainsString('"pk-totp": also', $output);
        self::assertStringContainsString('"pk-totp" logs in with the password and the other factors of the account', $output);
        self::assertStringContainsString('1 passkey of the passwordless login does not work under "' . self::TO . '"', $output);

        self::assertSame(['backupcodes', 'totp'], $this->methods('pk-totp'), 'only the passkey is gone');
        self::assertSame(['backupcodes', 'webauthn'], $this->methods('pk-codes'), 'another account is not touched');

        $client = new JoomlaClient(Stack::TARGET_URL);
        self::assertFalse($client->login('pk-totp', self::PASSWORD), 'the password alone is not enough: the second factor is asked for');
        $captive = $client->get('/administrator/index.php?option=com_users&view=captive&record_id=' . $this->recordId('pk-totp', 'totp'));
        self::assertSame(200, $captive['status']);
        self::assertSame(1, preg_match('~<form\b(?=[^>]*id="users-mfa-captive-form")[^>]*action="([^"]+)"~', $captive['body'], $form), 'the TOTP form is shown: ' . substr((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~<(script|style).*?</\1>~s', '', $captive['body']))), 0, 600));
        self::assertSame(1, preg_match('/name="([0-9a-f]{32})" value="1"/', $captive['body'], $token));
        $done = $client->post(html_entity_decode($form[1] ?? ''), ['code' => OathtoolOracle::code(self::TOTP), ($token[1] ?? '') => '1']);
        self::assertStringContainsString('task=logout', $done['body'], 'with its password and a TOTP code the account is logged in');

        self::assertFalse((new JoomlaClient(Stack::TARGET_URL))->login('pk-codes', self::PASSWORD), 'an account that keeps its passkeys is asked for them');
    }

    public function testTheWizardShowsThePasskeysInTheBoxBeforeYouLogIn(): void
    {
        [, $archive] = $this->backUp();
        $this->emptyTarget();
        (new RestoreBuilder(dirname(__DIR__, 2)))->build(self::TARGET . '/threadsafe-restore.php');
        file_put_contents(self::TARGET . '/threadsafe-restore-key.php', "<?php return '" . self::KEY . "';");
        copy($archive, self::TARGET . '/' . basename($archive));
        foreach (glob(self::TARGET . '/*') ?: [] as $file) {
            chmod($file, 0644);
        }

        $wizard = new WebWizard(baseUrl: Stack::TARGET_URL, scriptPath: '/threadsafe-restore.php');
        $journey = WizardJourney::restore($wizard, self::KEY, [
            'root' => '/var/www/html', 'db_host' => 'target-db', 'db_port' => '3306', 'db_name' => self::DATABASE, 'db_user' => 'root', 'db_password' => self::password(), 'db_prefix' => 'joom_',
            'f_from' => '', 'f_to' => self::TO, 'f_path' => '', 'f_mfaReset' => 'pk-codes',
        ]);
        $page = $journey['done']['body'];
        self::assertSame(1, preg_match('~<div class="box" id="login"><h3>Before you log in</h3>(.*?)</div>~s', $page, $box), 'the done page has the box');
        $text = html_entity_decode(strip_tags($box[1] ?? ''));
        self::assertStringContainsString('1 account uses a passkey as a second factor', $text);
        self::assertStringContainsString('"pk-totp": also TOTP and emergency codes.', $text);
        self::assertStringContainsString('"pk-codes" logs in with the password alone', $text);
        self::assertStringContainsString('passwordless login', $text);
        self::assertSame(1, substr_count($page, 'a passkey as a second factor'), 'the notice is in the box and nowhere else on the page');

        $wizard->request('POST', '/', ['action' => 'cleanup', 'csrf' => $wizard->csrf()]);
        @unlink(self::TARGET . '/' . basename($archive));
        @unlink(self::TARGET . '/' . basename($archive, '.zip') . '.json');

        self::assertSame(['backupcodes', 'totp', 'webauthn'], $this->methods('pk-totp'), 'an account that is not named keeps its passkey');
        self::assertSame([], $this->methods('pk-codes'), 'no other factor was left, so the emergency codes went with the passkey');
        $client = new JoomlaClient(Stack::TARGET_URL);
        self::assertTrue($client->login('pk-codes', self::PASSWORD), 'the account logs in with its password alone');
    }

    private static function password(): string
    {
        return getenv('DB_ROOT_PASSWORD') ?: 'prestashop';
    }

    private static function targetDb(): PDO
    {
        return new PDO('mysql:host=target-db;dbname=' . self::DATABASE . ';charset=utf8mb4', 'root', self::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** @return list<string> the methods of the account's records in the copy, sorted */
    private function methods(string $user): array
    {
        $query = self::targetDb()->prepare('SELECT m.method FROM joom_user_mfa m JOIN joom_users u ON u.id = m.user_id WHERE u.username = ? ORDER BY m.method');
        $query->execute([$user]);

        return array_values(array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function recordId(string $user, string $method): int
    {
        $query = self::targetDb()->prepare('SELECT m.id FROM joom_user_mfa m JOIN joom_users u ON u.id = m.user_id WHERE u.username = ? AND m.method = ?');
        $query->execute([$user, $method]);

        return (int) $query->fetchColumn();
    }

    /** @return array{string, string} the base directory and the archive */
    private function backUp(): array
    {
        $base = $this->tempDirectory();
        $data = $base . '/data';
        (new ProfileStore($data . '/profiles'))->save(SiteProfile::fromArray([
            'id' => 'site', 'name' => 'Seeded Joomla 6', 'type' => 'joomla', 'path' => self::SITE, 'storage' => $base . '/storage',
        ]));
        putenv('THREADSAFE_DATA=' . $data);
        try {
            [$code, $stdout, $stderr] = CliProcess::run(['backup', 'site'], 900);
            self::assertSame(0, $code, $stdout . $stderr);
        } finally {
            putenv('THREADSAFE_DATA');
        }
        $archives = glob($base . '/storage/site_*.zip') ?: [];
        self::assertCount(1, $archives);

        return [$base, $archives[0]];
    }

    /** An empty target: an empty directory owned by the web server and an empty database. */
    private function emptyTarget(): void
    {
        exec('find ' . escapeshellarg(self::TARGET) . ' -mindepth 1 -delete 2>&1', $ignored, $code);
        self::assertSame(0, $code, 'The target volume can be emptied.');
        exec('chown www-data:www-data ' . escapeshellarg(self::TARGET) . ' 2>&1', $ignored, $code);
        self::assertSame(0, $code);
        $admin = new PDO('mysql:host=target-db;charset=utf8mb4', 'root', self::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('DROP DATABASE IF EXISTS `' . self::DATABASE . '`');
        $admin->exec('CREATE DATABASE `' . self::DATABASE . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
}
