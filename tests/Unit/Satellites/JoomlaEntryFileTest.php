<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Satellites;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Web\AgentPlugin;

/**
 * The door of the Joomla component (`satellites/joomla/com_threadsafeconnector/site/agent.php`, docs/PHASE17.md 3.2): it runs without Joomla, reads the pointer
 * file in tmp and hands over to the tool only if the agent is switched on. Everything else is answered like a file that is not there. It is run as a real PHP
 * process, in the directory layout of a site, with a stand-in for the tool that says what it was handed.
 */
final class JoomlaEntryFileTest extends TestCase
{
    use TempDirectory;

    private const string SOURCE = '/satellites/joomla/com_threadsafeconnector';

    private string $tmp;

    private string $component;

    protected function setUp(): void
    {
        $site = (string) realpath($this->tempDirectory()) . '/site';
        $this->tmp = $site . '/tmp';
        $this->component = $site . '/components/com_threadsafeconnector';
        mkdir($this->component, 0777, true);
        mkdir($this->tmp, 0777, true);
        copy(dirname(__DIR__, 3) . self::SOURCE . '/site/agent.php', $this->component . '/agent.php');
        file_put_contents($this->component . '/threadsafe-backup.php', '<?php echo "TOOL " . (defined("THREADSAFE_WORKSPACE") ? THREADSAFE_WORKSPACE : "without a workspace");');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    /**
     * @return array{string, string} what the process printed and its exit code as text
     */
    private function ask(string $query = 'status', bool $withLog = false): array
    {
        $code = $query === '' ? '' : '$_GET = ["api" => ' . var_export($query, true) . '];';
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=0 -r ' . escapeshellarg($code . 'require ' . var_export($this->component . '/agent.php', true) . ';') . ($withLog ? ' 2>&1' : ' 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null')), $output, $status);

        return [implode("\n", $output), (string) $status];
    }

    private function pointer(string $source, int $mode = 0600): void
    {
        $file = $this->tmp . '/threadsafe-agent.php';
        file_put_contents($file, $source);
        chmod($file, $mode);
    }

    public function testAnAgentThatIsSwitchedOnHandsOverToTheToolWithTheWorkspaceOfThePointer(): void
    {
        $this->pointer(AgentPlugin::pointerSource('/srv/site/tmp/threadsafe-abc'));

        self::assertSame(['TOOL /srv/site/tmp/threadsafe-abc', '0'], $this->ask());
    }

    public function testWithoutAnApiRequestThePageOfTheWizardIsNotShown(): void
    {
        $this->pointer(AgentPlugin::pointerSource('/srv/site/tmp/threadsafe-abc'));

        self::assertSame(['Not found.', '0'], $this->ask(''), 'the tool would answer with its page "No access key yet", which tells a stranger what lies here');
    }

    public function testAMissingOrSwitchedOffPointerAnswersLikeAFileThatIsNotThere(): void
    {
        self::assertSame('Not found.', $this->ask()[0], 'no pointer: the component was never set up');

        $this->pointer(AgentPlugin::pointerSource('/srv/site/tmp/threadsafe-abc', false));
        self::assertSame('Not found.', $this->ask()[0], 'the agent is switched off');
    }

    public function testADamagedOrForeignPointerIsRefused(): void
    {
        foreach (['<?php return ["workspace" => "/x"];', AgentPlugin::POINTER_PREFIX . 'garbage', AgentPlugin::POINTER_PREFIX . '{"on":true}', AgentPlugin::POINTER_PREFIX . '{"workspace":5,"on":true}'] as $source) {
            $this->pointer($source);
            self::assertSame('Not found.', $this->ask()[0], $source);
        }
    }

    public function testTheReasonOfARefusalGoesToTheErrorLogAndNeverToTheRequester(): void
    {
        $this->pointer(AgentPlugin::POINTER_PREFIX . 'garbage');

        self::assertSame('Not found.', $this->ask()[0]);
        self::assertStringContainsString('is damaged', $this->ask('status', true)[0]);
    }

    public function testAPointerThatOthersCanReadIsRefused(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('file modes');
        }
        $this->pointer(AgentPlugin::pointerSource('/srv/site/tmp/threadsafe-abc'), 0644);

        self::assertSame('Not found.', $this->ask()[0]);
    }

    public function testAFileFetchedThroughTheWebPrintsNothingOfWhatItHolds(): void
    {
        $this->pointer(AgentPlugin::pointerSource('/srv/site/tmp/threadsafe-abc'));
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->tmp . '/threadsafe-agent.php') . ' 2>&1', $output);

        self::assertSame([], $output, 'run as a script, the pointer ends at its first line');
    }

    public function testEveryPhpFileOfTheComponentParsesAndTheManifestNamesTheFilesThatExist(): void
    {
        $root = dirname(__DIR__, 3) . self::SOURCE;
        foreach (['script.php', 'site/agent.php', 'admin/threadsafeconnector.php', 'admin/includes/connector.php', 'admin/includes/page.php'] as $file) {
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($root . '/' . $file) . ' 2>&1', $output, $status);
            self::assertSame(0, $status, $file . ': ' . implode(' ', $output));
        }

        $manifest = simplexml_load_file($root . '/com_threadsafeconnector.xml');
        self::assertNotFalse($manifest);
        self::assertSame('8.4', (string) $manifest->php_minimum);
        self::assertSame('script.php', (string) $manifest->scriptfile);
        foreach ([['site', $manifest->files], ['admin', $manifest->administration->files]] as [$folder, $files]) {
            foreach ($files->filename as $name) {
                if ((string) $name === 'threadsafe-backup.php') {
                    continue;   // the release build puts the tool there (docs/PHASE17.md work package 4)
                }
                self::assertFileExists($root . '/' . $folder . '/' . $name, 'the manifest names it');
            }
            foreach ($files->folder as $name) {
                self::assertDirectoryExists($root . '/' . $folder . '/' . $name);
            }
        }
    }
}
