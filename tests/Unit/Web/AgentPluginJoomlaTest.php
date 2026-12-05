<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Crypto\AgeKeys;
use ThreadSafe\Profile\ProfileException;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Web\AgentPlugin;
use ThreadSafe\Web\BackupWorkspace;

/**
 * What the Joomla component `com_threadsafeconnector` asks of the tool (docs/PHASE17.md 3.5): the same class as the WordPress plugin and the PrestaShop
 * module, with the site root where the pointer lies (a place that an update of the component does not reach) and the workspace in `tmp`.
 */
final class AgentPluginJoomlaTest extends TestCase
{
    use TempDirectory;

    private string $site;

    private string $component;

    private string $tmp;

    protected function setUp(): void
    {
        $this->site = (string) realpath($this->tempDirectory()) . '/site';
        $this->component = $this->site . '/components/com_threadsafeconnector';
        $this->tmp = $this->site . '/tmp';
        foreach ([$this->component, $this->tmp, $this->site . '/libraries/src', $this->site . '/administrator'] as $directory) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($this->site . '/libraries/src/Version.php', "<?php\nfinal class Version\n{\n    public const MAJOR_VERSION = 6;\n    public const MINOR_VERSION = 2;\n    public const PATCH_VERSION = 0;\n}\n");
        copy(dirname(__DIR__, 2) . '/fixtures/joomla/configuration-6.2.php', $this->site . '/configuration.php');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function component(): AgentPlugin
    {
        return new AgentPlugin($this->site, $this->site, $this->component, null, 'threadsafe-backup.php', 'joomla');
    }

    public function testActivationMakesTheWorkspaceInTmpAndWritesThePointerBesideTheConfiguration(): void
    {
        $workspace = $this->component()->activate($this->tmp);

        self::assertMatchesRegularExpression('~/tmp/threadsafe-[0-9a-f]{16}$~', $workspace->directory());
        self::assertSame($workspace->directory(), $this->component()->workspacePath());
        self::assertTrue($this->component()->isOn());
        self::assertFileExists($this->site . '/threadsafe-agent.php', 'where the door finds it: outside the component directory, which an update replaces');
        self::assertFileDoesNotExist($this->component . '/threadsafe-agent.php');
    }

    public function testSavingMakesTheProfileOfAJoomlaSiteAndLeavesOutWhatMustNotTravel(): void
    {
        $workspace = $this->component()->activate($this->tmp);
        $key = AgeKeys::generate()['public'];

        $this->component()->save($workspace, $key, '*.log', '250M');

        $profile = $workspace->profiles()->load(BackupWorkspace::PROFILE);
        self::assertSame('joomla', $profile->type);
        self::assertSame($this->site, $profile->path);
        self::assertSame([$key], $profile->encryption?->recipients);
        self::assertContains('/components/com_threadsafeconnector/agent.php', $profile->excludePaths, 'a copy of the site must not carry the door');
        self::assertContains('/threadsafe-agent.php', $profile->excludePaths, 'nor the pointer to the workspace');
        self::assertContains('/tmp/' . basename($workspace->directory()) . '/', $profile->excludePaths, 'the workspace inside the site is left out');
        self::assertContains('*.log', $profile->excludePaths);
    }

    public function testAnotherWebsiteTypeIsRefusedWithTheNameOfTheRightOne(): void
    {
        $workspace = $this->component()->activate($this->tmp);
        unlink($this->site . '/libraries/src/Version.php');

        $this->expectException(ProfileException::class);
        $this->expectExceptionMessage('not recognised as a Joomla site');

        $this->component()->save($workspace, AgeKeys::generate()['public'], '', '');
    }

    public function testAConfigurationWithoutADatabaseAccessIsNamedInTheMessage(): void
    {
        $workspace = $this->component()->activate($this->tmp);
        file_put_contents($this->site . '/configuration.php', "<?php\nclass JConfig {\n    public \$sitename = 'x';\n}\n");

        $this->expectException(ProfileException::class);
        $this->expectExceptionMessageMatches('~configuration\.php|database~');

        $this->component()->save($workspace, AgeKeys::generate()['public'], '', '');
    }

    public function testTheArchivesOfWordPressBackupPluginsAreNotLookedForInAJoomlaSite(): void
    {
        $workspace = $this->component()->activate($this->tmp);
        mkdir($this->site . '/updraft', 0777, true);

        self::assertSame([], $this->component()->otherBackups($workspace));
    }

    public function testUninstallRemovesThePointerAndKeepsTheArchivesUnlessAsked(): void
    {
        $workspace = $this->component()->activate($this->tmp);
        $storage = (string) $workspace->existingStorage();
        file_put_contents($storage . '/customer.zip', 'an archive');

        $this->component()->uninstall(false);

        self::assertFileDoesNotExist($this->site . '/threadsafe-agent.php');
        self::assertFileExists($storage . '/customer.zip');
    }
}
