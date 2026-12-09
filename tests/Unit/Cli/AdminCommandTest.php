<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Admin\AdminStore;
use ThreadSafe\Admin\AuditLog;
use ThreadSafe\Admin\Config;
use ThreadSafe\Auth\Base64Url;
use ThreadSafe\Auth\PasskeyStore;
use ThreadSafe\Auth\Passkeys;
use ThreadSafe\Auth\RecoveryCodes;
use ThreadSafe\Auth\TwoFactorStore;
use ThreadSafe\Cli\AdminCommand;
use ThreadSafe\Cli\Application;
use ThreadSafe\Cli\BufferedOutput;
use ThreadSafe\Tests\Support\SoftwareAuthenticator;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * `threadsafe admin`: the administrator and the switch of the web interface.
 */
final class AdminCommandTest extends TestCase
{
    use TempDirectory;

    private string $data;

    protected function setUp(): void
    {
        $this->data = $this->tempDirectory() . '/data';
        putenv('THREADSAFE_ADMIN_PASSWORD');
    }

    protected function tearDown(): void
    {
        putenv('THREADSAFE_ADMIN_PASSWORD');
        $this->cleanUpTempDirectories();
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function cli(array $arguments): array
    {
        $output = new BufferedOutput();
        $code = (new Application([new AdminCommand($this->data)]))->run(['threadsafe', 'admin', ...$arguments], $output);

        return [$code, $output->stdout(), $output->stderr()];
    }

    private function passwordFile(string $password = "a long enough password\n"): string
    {
        $file = $this->tempDirectory() . '/password.txt';
        file_put_contents($file, $password);

        return $file;
    }

    public function testThePasswordComesFromAFileAndTheInterfaceStaysOff(): void
    {
        [$code, $out] = $this->cli(['password', '--password-file=' . $this->passwordFile()]);

        self::assertSame(0, $code);
        self::assertStringContainsString('is set', $out);
        self::assertStringContainsString('still switched off', $out);
        self::assertTrue((new AdminStore($this->data . '/admin.json'))->verify('admin', 'a long enough password'), 'the line break of the file is not part of it');
        self::assertFalse(Config::load($this->data . '/config.json')->enabled());
        self::assertStringContainsString('Require all denied', (string) file_get_contents($this->data . '/.htaccess'), 'the data directory is closed to the web');
    }

    private function switchTwoFactorOn(): void
    {
        (new TwoFactorStore($this->data . '/two-factor.json'))->enable('admin', 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', RecoveryCodes::generate());
    }

    public function testTheSecondFactorIsOffUntilItIsSwitchedOnInTheBrowser(): void
    {
        [$code, $out] = $this->cli(['two-factor']);
        [, $status] = $this->cli(['status']);
        [, $json] = $this->cli(['status', '--json']);

        self::assertSame(0, $code);
        self::assertSame("Second factor:  off\n", $out);
        self::assertStringContainsString('Second factor:  off', $status);
        self::assertFalse(json_decode($json, true)['twoFactor']['on']);
        self::assertSame(0, $this->cli(['two-factor', 'status'])[0]);
        self::assertFileDoesNotExist($this->data . '/two-factor.json', 'asking writes nothing');
    }

    public function testTheStatusSaysSinceWhenAndHowManyRecoveryCodesAreLeft(): void
    {
        $this->switchTwoFactorOn();

        [, $out] = $this->cli(['two-factor']);
        [, $json] = $this->cli(['status', '--json']);

        self::assertMatchesRegularExpression('/^Second factor:  on since \d{4}-\d\d-\d\dT[\d:]+Z \(10 recovery codes left\)$/', trim($out));
        $state = json_decode($json, true)['twoFactor'];
        self::assertTrue($state['on']);
        self::assertSame(10, $state['recoveryLeft']);
        self::assertStringNotContainsString('GEZDGNBV', $json . $out, 'the secret is never printed');
    }

    public function testDisableSwitchesTheSecondFactorOffAndWritesTheAuditLog(): void
    {
        $this->switchTwoFactorOn();

        [$code, $out] = $this->cli(['two-factor', '--disable']);

        self::assertSame(0, $code);
        self::assertStringContainsString('The second factor is off.', $out);
        self::assertFileDoesNotExist($this->data . '/two-factor.json');
        $audit = (new AuditLog($this->data . '/audit.log'))->recent(1)[0];
        self::assertSame('twofactor.disabled', $audit['event']);
        self::assertSame('command line', $audit['source']);
        self::assertStringContainsString('was not on', $this->cli(['two-factor', '--disable'])[1]);
    }

    public function testDisableRemovesAFileThatCannotBeReadAndStatusSaysItIsDamaged(): void
    {
        mkdir($this->data, 0700, true);
        file_put_contents($this->data . '/two-factor.json', '{ damaged');

        [$statusCode, $statusOut, $statusErr] = $this->cli(['two-factor']);
        self::assertSame(2, $statusCode);
        self::assertStringContainsString('DAMAGED', $statusOut);
        self::assertStringContainsString('admin two-factor --disable', $statusErr);
        self::assertTrue(json_decode($this->cli(['status', '--json'])[1], true)['twoFactor']['damaged']);

        [$code, $out] = $this->cli(['two-factor', '--disable']);

        self::assertSame(0, $code);
        self::assertStringContainsString('was damaged and is removed', $out);
        self::assertFileDoesNotExist($this->data . '/two-factor.json');
    }

    public function testTheSecondFactorCannotBeSwitchedOnFromTheCommandLine(): void
    {
        [$code, , $err] = $this->cli(['two-factor', 'enable']);

        self::assertSame(1, $code);
        self::assertStringContainsString('Security page', $err);
        self::assertSame(1, $this->cli(['two-factor', 'status', '--disable'])[0]);
        self::assertFileDoesNotExist($this->data . '/two-factor.json');
    }

    public function testTheRequirementIsASettingThatCanBeSetOnTheCommandLine(): void
    {
        self::assertFalse(Config::load($this->data . '/config.json')->requireTwoFactor());

        [$code, $out] = $this->cli(['set', 'web.requireTwoFactor', 'true']);

        self::assertSame(0, $code);
        self::assertStringContainsString('web.requireTwoFactor is now true', $out);
        self::assertTrue(Config::load($this->data . '/config.json')->requireTwoFactor());
        self::assertStringContainsString('web.requireTwoFactor', $this->cli(['status'])[1]);
    }

    public function testThePasswordCanComeFromTheEnvironment(): void
    {
        putenv('THREADSAFE_ADMIN_PASSWORD=from the environment');

        [$code] = $this->cli(['password']);

        self::assertSame(0, $code);
        self::assertTrue((new AdminStore($this->data . '/admin.json'))->verify('admin', 'from the environment'));
    }

    public function testWithoutAFileOrTheEnvironmentAndWithoutATerminalItSaysWhatToDo(): void
    {
        [$code, , $err] = $this->cli(['password']);

        self::assertSame(1, $code);
        self::assertStringContainsString('--password-file', $err);
        self::assertFileDoesNotExist($this->data . '/admin.json');
    }

    public function testAWeakPasswordIsRefusedAndNothingIsWritten(): void
    {
        [$code, , $err] = $this->cli(['password', '--password-file=' . $this->passwordFile('short')]);

        self::assertSame(2, $code);
        self::assertStringContainsString('at least', $err);
        self::assertFileDoesNotExist($this->data . '/admin.json');
    }

    public function testPasswordsAreNeverOptionValues(): void
    {
        [$code, , $err] = $this->cli(['password', '--password=secret secret']);

        self::assertSame(1, $code);
        self::assertStringContainsString('Unknown option --password', $err);
    }

    public function testTheInterfaceCannotBeSwitchedOnWithoutAnAdministrator(): void
    {
        [$code, , $err] = $this->cli(['enable']);

        self::assertSame(2, $code);
        self::assertStringContainsString('no administrator', $err);
        self::assertFalse(Config::load($this->data . '/config.json')->enabled());
    }

    public function testEnableAndDisableChangeOnlyTheSwitchAndAreRecorded(): void
    {
        $this->cli(['password', '--password-file=' . $this->passwordFile()]);
        Config::load($this->data . '/config.json')->with('web.sessionIdleMinutes', 30)->save($this->data . '/config.json');

        [$code, $out] = $this->cli(['enable']);
        self::assertSame(0, $code);
        self::assertStringContainsString('switched on', $out);
        $config = Config::load($this->data . '/config.json');
        self::assertTrue($config->enabled());
        self::assertSame(1800, $config->sessionIdleSeconds(), 'the other settings stay');

        $this->cli(['disable']);
        self::assertFalse(Config::load($this->data . '/config.json')->enabled());
        $events = array_column((new AuditLog($this->data . '/audit.log'))->recent(10), 'event');
        self::assertSame(['web.disabled', 'web.enabled', 'password.changed'], $events);
    }

    public function testStatusTellsWhatIsSetAndNeverShowsAHash(): void
    {
        $this->cli(['password', '--password-file=' . $this->passwordFile()]);
        file_put_contents($this->data . '/setup-key.php', "<?php return 'x';");

        [$code, $out] = $this->cli(['status']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Web interface:  off', $out);
        self::assertStringContainsString('Administrator:  set', $out);
        self::assertStringContainsString('Setup key file: present', $out);
        self::assertStringNotContainsString('$argon2', $out);
        self::assertStringNotContainsString('$2y$', $out);

        [, $json] = $this->cli(['status', '--json']);
        $state = json_decode($json, true);
        self::assertIsArray($state);
        self::assertFalse($state['enabled']);
        self::assertTrue($state['administrator']);
        self::assertSame(1, preg_match('/^(argon2id|bcrypt)$/', $state['passwordAlgorithm']));
    }

    public function testUnknownActionsAndMissingActionsAreUsageErrors(): void
    {
        self::assertSame(1, $this->cli([])[0]);
        self::assertSame(1, $this->cli(['frobnicate'])[0]);
        self::assertSame(1, $this->cli(['status', 'extra'])[0]);
        self::assertSame(1, $this->cli(['set'])[0]);
        self::assertSame(1, $this->cli(['set', 'schedule.timezone'])[0]);
        self::assertSame(1, $this->cli(['set', 'schedule.timezone', 'UTC', 'extra'])[0]);
    }

    public function testSettingsAreChangedAndListedAndTheChangeIsAudited(): void
    {
        [$code, $out] = $this->cli(['set', 'schedule.timezone', 'Europe/Berlin']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString("schedule.timezone is now 'Europe/Berlin'", $out);
        [$code] = $this->cli(['set', 'cron.mode', 'ticks']);
        self::assertSame(0, $code);
        [$code] = $this->cli(['set', 'schedule.graceMinutes', '120']);
        self::assertSame(0, $code);

        $config = Config::load($this->data . '/config.json');
        self::assertSame('Europe/Berlin', $config->scheduleZone()->getName());
        self::assertSame('ticks', $config->cronMode());
        self::assertSame(120, $config->scheduleGraceMinutes());
        self::assertSame(15, $config->expectedIntervalMinutes(), 'what was not set has its default');

        [, $out] = $this->cli(['status']);
        self::assertStringContainsString('schedule.timezone', $out);
        self::assertStringContainsString('Europe/Berlin', $out);
        self::assertStringContainsString('cron.mode', $out);
        self::assertStringContainsString('settings.changed', (string) file_get_contents($this->data . '/audit.log'));

        [$code] = $this->cli(['set', 'schedule.timezone', '']);
        self::assertSame(0, $code, 'an empty value means the time zone of PHP');
        self::assertSame(date_default_timezone_get(), Config::load($this->data . '/config.json')->scheduleZone()->getName());
    }

    public function testTheSecretOfTheTriggerIsMadeShownReplacedAndRemoved(): void
    {
        [$code, $out] = $this->cli(['cron-secret']);

        self::assertSame(0, $code, $out);
        $secret = trim((string) file_get_contents($this->data . '/cron-secret'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        self::assertStringContainsString('/cron/' . $secret, $out);
        self::assertStringContainsString('threadsafe cron -q', $out, 'the crontab line for the command');
        self::assertStringContainsString('curl -fsS', $out, 'and the one for the address');
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0600, fileperms($this->data . '/cron-secret') & 0777);
        }
        $audit = (string) file_get_contents($this->data . '/audit.log');
        self::assertStringContainsString('cron.secret.made', $audit);
        self::assertStringNotContainsString($secret, $audit, 'the secret is in no log');

        [, $shown] = $this->cli(['cron-secret', '--show']);
        self::assertStringContainsString($secret, $shown);
        self::assertSame($secret, trim((string) file_get_contents($this->data . '/cron-secret')), '--show makes none');

        [, $again] = $this->cli(['cron-secret']);
        self::assertStringContainsString('an older one no longer works', $again);
        self::assertNotSame($secret, trim((string) file_get_contents($this->data . '/cron-secret')));

        [$code] = $this->cli(['cron-secret', '--remove']);
        self::assertSame(0, $code);
        self::assertFileDoesNotExist($this->data . '/cron-secret');
        self::assertSame(2, $this->cli(['cron-secret', '--show'])[0], 'nothing to show');
        self::assertSame(1, $this->cli(['cron-secret', '--show', '--remove'])[0]);
    }

    public function testASettingThatDoesNotExistOrIsOutOfRangeIsRefusedAndNothingIsWritten(): void
    {
        foreach ([['nonsense.key', '1'], ['schedule.timezone', 'Mars/Olympus'], ['cron.mode', 'sometimes'], ['schedule.graceMinutes', '0'], ['schedule.expectedIntervalMinutes', '2000']] as [$key, $value]) {
            [$code, , $err] = $this->cli(['set', $key, $value]);
            self::assertSame(2, $code, "$key $value: $err");
        }
        self::assertFileDoesNotExist($this->data . '/config.json');
    }

    /** @return list<string> the names of the passkeys that were stored */
    private function storePasskeys(string ...$names): array
    {
        $store = new PasskeyStore($this->data . '/passkeys.json');
        $handle = $store->userHandle();
        $rp = new Passkeys('admin.example.test', 'https://admin.example.test');
        $ids = [];
        foreach ($names as $name) {
            $challenge = Passkeys::newChallenge();
            $device = new SoftwareAuthenticator();
            $credential = $rp->verifyRegistration($challenge, $device->register($rp->registrationOptions($challenge, $handle, 'admin', [])), []);
            $store->add('admin', 'admin.example.test', $handle, $credential, $name);
            $ids[] = Base64Url::encode($credential->id);
        }

        return $ids;
    }

    public function testPasskeyListShowsTheNamesAndKindsAndWritesNothing(): void
    {
        [$code, $out] = $this->cli(['passkey']);
        self::assertSame(0, $code);
        self::assertStringContainsString('No passkeys. The login asks for the password.', $out);
        self::assertFileDoesNotExist($this->data . '/passkeys.json');

        $ids = $this->storePasskeys('Phone', 'Laptop');
        [$code, $out] = $this->cli(['passkey', 'list']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Passkeys of admin.example.test:', $out);
        self::assertStringContainsString('Phone', $out);
        self::assertStringContainsString('Laptop', $out);
        self::assertStringContainsString(substr($ids[0], 0, 8), $out);
        self::assertStringContainsString('only on this device', $out);
        self::assertStringContainsString('not used yet', $out);
    }

    public function testPasskeyRemoveTakesTheNameOrTheStartOfTheIdAndWritesTheAuditLog(): void
    {
        $ids = $this->storePasskeys('Phone', 'Laptop', 'Key');

        [$code, $out] = $this->cli(['passkey', 'remove', 'Phone']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Removed the passkey "Phone".', $out);
        self::assertSame('passkey.removed', (new AuditLog($this->data . '/audit.log'))->recent(1)[0]['event']);

        // an id is base64url and may begin with a dash (one in 64): it is given after "--", which is always right
        [$code] = $this->cli(['passkey', 'remove', '--', substr($ids[1], 0, 8)]);
        self::assertSame(0, $code);
        self::assertSame(['Key'], array_map(static fn ($p): string => $p->name, (new PasskeyStore($this->data . '/passkeys.json'))->all()));
    }

    public function testPasskeyRemoveRefusesWhatItCannotTellApart(): void
    {
        $this->storePasskeys('Phone', 'Phone 2');

        self::assertSame(2, $this->cli(['passkey', 'remove', 'Nobody'])[0]);
        self::assertSame(2, $this->cli(['passkey', 'remove', 'abc'])[0], 'a start shorter than 4 characters is not looked up');
        self::assertSame(1, $this->cli(['passkey', 'remove'])[0], 'a name is needed');
        self::assertSame(1, $this->cli(['passkey', 'delete', 'x'])[0]);
        self::assertSame(1, $this->cli(['passkey', 'list', 'extra'])[0]);
        self::assertCount(2, (new PasskeyStore($this->data . '/passkeys.json'))->all());
    }

    public function testPasskeyRemoveAllRemovesEveryOneAndTheFile(): void
    {
        $this->storePasskeys('Phone', 'Laptop');

        [$code, $out] = $this->cli(['passkey', 'remove-all']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Removed 2 passkeys. The login asks for the password.', $out);
        self::assertFileDoesNotExist($this->data . '/passkeys.json');
        self::assertSame('passkey.removed.all', (new AuditLog($this->data . '/audit.log'))->recent(1)[0]['event']);
        self::assertStringContainsString('There were no passkeys.', $this->cli(['passkey', 'remove-all'])[1]);
    }

    public function testADamagedFileIsShownAsDamagedAndRemoveAllClearsIt(): void
    {
        mkdir($this->data, 0700, true);
        file_put_contents($this->data . '/passkeys.json', '{ damaged');

        [$code, $out] = $this->cli(['passkey']);
        self::assertSame(0, $code);
        self::assertStringContainsString('DAMAGED', $out);
        self::assertStringContainsString('The password login is not affected.', $out);
        self::assertSame(2, $this->cli(['passkey', 'remove', 'Phone'])[0], 'a damaged file is not worked on, it is removed');

        [$code, $out] = $this->cli(['passkey', 'remove-all']);
        self::assertSame(0, $code);
        self::assertStringContainsString('could not be read and is removed', $out);
        self::assertFileDoesNotExist($this->data . '/passkeys.json');
    }
}
