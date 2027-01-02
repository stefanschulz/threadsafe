<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use ThreadSafe\Archive\ZipReader;
use ThreadSafe\Build\ConnectorBuilder;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * The ZIP of the WordPress plugin (docs/PHASE13.md 9.12): the files of the plugin with the version in the header of the main file, the built tool next to
 * them, one top directory named as WordPress expects, and the same bytes for the same input.
 */
final class ConnectorBuilderTest extends TestCase
{
    use TempDirectory;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->tempDirectory();
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function tool(): string
    {
        $file = $this->directory . '/built/threadsafe-backup.php';
        @mkdir(dirname($file));
        file_put_contents($file, '<?php // the tool');

        return $file;
    }

    /**
     * @return array<string, string> name => content
     */
    private function entries(string $zipPath): array
    {
        $zip = ZipReader::open($zipPath);
        $entries = [];
        foreach ($zip->entries() as $entry) {
            $entries[$entry->name] = $zip->contents($entry);
        }

        return $entries;
    }

    public function testThePackageHoldsThePluginAndTheToolUnderOneDirectory(): void
    {
        $zip = $this->directory . '/out/' . ConnectorBuilder::packageName('1.1.0');

        $names = (new ConnectorBuilder(dirname(__DIR__, 3)))->write($zip, $this->tool(), '1.1.0', 1_700_000_000);

        $entries = $this->entries($zip);
        self::assertSame($names, array_keys($entries));
        foreach (array_keys($entries) as $name) {
            self::assertStringStartsWith('threadsafe-connector/', $name);
        }
        foreach (['threadsafe-connector.php', 'agent.php', 'uninstall.php', 'includes/plugin.php', 'includes/boot.php', 'threadsafe-backup.php'] as $file) {
            self::assertArrayHasKey('threadsafe-connector/' . $file, $entries);
        }
        self::assertSame('<?php // the tool', $entries['threadsafe-connector/threadsafe-backup.php']);
        self::assertMatchesRegularExpression('/^ \* Version:\s+1\.1\.0\s*$/m', $entries['threadsafe-connector/threadsafe-connector.php']);
        self::assertStringNotContainsString('0.0.0-dev', $entries['threadsafe-connector/threadsafe-connector.php']);
    }

    public function testTwoBuildsOfOneInputAreTheSameBytes(): void
    {
        $builder = new ConnectorBuilder(dirname(__DIR__, 3));
        $tool = $this->tool();
        $builder->write($this->directory . '/a.zip', $tool, '1.1.0-rc.1', 1_700_000_000);
        $builder->write($this->directory . '/b.zip', $tool, '1.1.0-rc.1', 1_700_000_000);

        self::assertSame(hash_file('sha256', $this->directory . '/a.zip'), hash_file('sha256', $this->directory . '/b.zip'));
    }

    public function testAVersionThatIsNotOneIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        ConnectorBuilder::stampVersion(" * Version:           0.0.0-dev\n", 'latest');
    }

    public function testAHeaderWithoutExactlyOneVersionLineIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one');

        ConnectorBuilder::stampVersion("<?php\n/** no version here */\n", '1.0.0');
    }

    public function testEveryKindOfConnectorHasAZipNameThatSaysWhichOneItIs(): void
    {
        self::assertSame('threadsafe-connector-wordpress-1.4.0.zip', ConnectorBuilder::packageName('1.4.0'));
        self::assertSame('threadsafe-connector-prestashop-1.4.0.zip', ConnectorBuilder::packageName('1.4.0', 'prestashop'));
        self::assertSame('threadsafe-connector-joomla-1.4.0.zip', ConnectorBuilder::packageName('1.4.0', 'joomla'));
    }

    public function testThePackageOfTheModuleHoldsItsFilesAndTheToolUnderTheDirectoryOfPrestaShop(): void
    {
        $name = ConnectorBuilder::packageName('1.3.0', 'prestashop');
        self::assertSame('threadsafe-connector-prestashop-1.3.0.zip', $name);
        $zip = $this->directory . '/out/' . $name;

        $builder = new ConnectorBuilder(dirname(__DIR__, 3), 'prestashop');
        $names = $builder->write($zip, $this->tool(), '1.3.0', 1_700_000_000);

        self::assertSame('threadsafeconnector', $builder->directory());
        $entries = $this->entries($zip);
        self::assertSame($names, array_keys($entries));
        foreach (array_keys($entries) as $entry) {
            self::assertStringStartsWith('threadsafeconnector/', $entry);
        }
        foreach (['threadsafeconnector.php', 'agent.php', 'index.php', '.htaccess', 'includes/page.php', 'threadsafe-backup.php'] as $file) {
            self::assertArrayHasKey('threadsafeconnector/' . $file, $entries);
        }
        self::assertSame('<?php // the tool', $entries['threadsafeconnector/threadsafe-backup.php']);
        self::assertStringContainsString("\$this->version = '1.3.0';", $entries['threadsafeconnector/threadsafeconnector.php']);
        self::assertStringNotContainsString('0.0.0-dev', $entries['threadsafeconnector/threadsafeconnector.php']);
    }

    public function testTheLineOfTheVersionOfTheModuleIsFoundOnceOrRefused(): void
    {
        self::assertSame("\$this->version = '2.0.0-rc.1';", ConnectorBuilder::stampVersion("\$this->version = '0.0.0-dev';", '2.0.0-rc.1', 'prestashop'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one');

        ConnectorBuilder::stampVersion("<?php // no version\n", '2.0.0', 'prestashop');
    }

    public function testThePackageOfTheJoomlaComponentHasItsManifestAtTheRootAndTheToolInSite(): void
    {
        $name = ConnectorBuilder::packageName('1.4.0', 'joomla');
        self::assertSame('threadsafe-connector-joomla-1.4.0.zip', $name);
        $zip = $this->directory . '/out/' . $name;

        $names = (new ConnectorBuilder(dirname(__DIR__, 3), 'joomla'))->write($zip, $this->tool(), '1.4.0', 1_700_000_000);

        $entries = $this->entries($zip);
        self::assertSame($names, array_keys($entries));
        foreach (['com_threadsafeconnector.xml', 'script.php', 'site/.htaccess', 'site/agent.php', 'site/threadsafe-backup.php', 'admin/threadsafeconnector.php', 'admin/includes/connector.php', 'admin/includes/page.php'] as $file) {
            self::assertArrayHasKey($file, $entries, 'Joomla wants the manifest at the root of the archive');
        }
        self::assertSame('<?php // the tool', $entries['site/threadsafe-backup.php']);
        self::assertStringContainsString('<version>1.4.0</version>', $entries['com_threadsafeconnector.xml']);
        self::assertStringNotContainsString('0.0.0-dev', $entries['com_threadsafeconnector.xml']);
    }

    public function testTheVersionElementOfTheManifestIsFoundOnceOrRefused(): void
    {
        self::assertSame('<version>2.0.0-rc.1</version>', ConnectorBuilder::stampVersion('<version>0.0.0-dev</version>', '2.0.0-rc.1', 'joomla'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one');

        ConnectorBuilder::stampVersion('<extension/>', '2.0.0', 'joomla');
    }

    public function testAKindThatDoesNotExistIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no satellite of the kind');

        new ConnectorBuilder(dirname(__DIR__, 3), 'drupal');
    }

    public function testAMissingToolIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is missing');

        (new ConnectorBuilder(dirname(__DIR__, 3)))->write($this->directory . '/x.zip', $this->directory . '/none.php', '1.1.0', 1);
    }

    public function testExtendantJsonNamesEveryConnectorWithTheVersionOfTheRelease(): void
    {
        $manifest = json_decode(ConnectorBuilder::extendantManifest('1.10.0'), true, 8, JSON_THROW_ON_ERROR);

        self::assertSame(['download', 'threadsafe', 'ThreadSafe'], [$manifest['type'], $manifest['element'], $manifest['name']]);
        self::assertSame([
            ['type' => 'joomla', 'element' => 'com_threadsafeconnector', 'version' => '1.10.0', 'zip' => 'threadsafe-connector-joomla-1.10.0.zip', 'name' => 'ThreadSafe Connector', 'description' => $manifest['packages'][0]['description'], 'targetplatform' => '(5\.4|6\.[0-9]+).*'],
            ['type' => 'wordpress', 'element' => 'threadsafe-connector', 'version' => '1.10.0', 'zip' => 'threadsafe-connector-wordpress-1.10.0.zip'],
            ['type' => 'prestashop', 'element' => 'threadsafeconnector', 'version' => '1.10.0', 'zip' => 'threadsafe-connector-prestashop-1.10.0.zip'],
        ], $manifest['packages']);
        $xml = (string) file_get_contents(dirname(__DIR__, 3) . '/satellites/joomla/com_threadsafeconnector/com_threadsafeconnector.xml');
        self::assertLessThanOrEqual(100, strlen($manifest['packages'][0]['name']));
        self::assertStringContainsString('<name>' . $manifest['packages'][0]['name'] . '</name>', $xml, 'the update list names it as the extension manager does');
        self::assertStringContainsString('<description>' . $manifest['packages'][0]['description'], $xml, 'and says the same about it');
        self::assertSame(1, preg_match('/^' . $manifest['packages'][0]['targetplatform'] . '$/', '5.4'));
        self::assertSame(1, preg_match('/^' . $manifest['packages'][0]['targetplatform'] . '$/', '6.1'));
        self::assertSame(0, preg_match('/^' . $manifest['packages'][0]['targetplatform'] . '$/', '5.3'));
    }

    /** The addresses are fixed for good: an installed connector asks there. */
    public function testTheConnectorsNameTheAddressOfTheirUpdates(): void
    {
        $root = dirname(__DIR__, 3) . '/satellites/';

        self::assertStringContainsString('https://www.the-loom.de/extensions/threadsafe/joomla/update.xml</server>', (string) file_get_contents($root . 'joomla/com_threadsafeconnector/com_threadsafeconnector.xml'));
        self::assertStringContainsString(' * Update URI:        https://www.the-loom.de/extensions/threadsafe/wordpress/', (string) file_get_contents($root . 'wordpress/threadsafe-connector/threadsafe-connector.php'));
        self::assertStringContainsString("'https://www.the-loom.de/extensions/threadsafe/wordpress/update.json'", (string) file_get_contents($root . 'wordpress/threadsafe-connector/includes/plugin.php'));
    }
}
