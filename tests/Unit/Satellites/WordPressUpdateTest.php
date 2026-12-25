<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Satellites;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What the WordPress plugin does about its own updates: the window "View details" and the check of the downloaded package against the checksum of the
 * update address. WordPress is stood in for by a few functions, so each test runs in a process of its own.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WordPressUpdateTest extends TestCase
{
    private const string FILE = 'threadsafe-connector/threadsafe-connector.php';

    private const string PACKAGE = 'https://www.the-loom.de/extensions/threadsafe/wordpress/connector.zip';

    protected function setUp(): void
    {
        define('ABSPATH', __DIR__);
        define('THREADSAFE_CONNECTOR_FILE', self::FILE);
        require dirname(__DIR__, 2) . '/Support/wordpress-update-stubs.php';
        require dirname(__DIR__, 3) . '/satellites/wordpress/threadsafe-connector/includes/plugin.php';
        $this->answer(['name' => 'ThreadSafe Connector', 'slug' => 'threadsafe-connector', 'version' => '9.0.0', 'package' => self::PACKAGE,
            'sha256' => hash('sha256', 'the package'), 'changelog' => '<p>New.</p>']);
    }

    /** @param array<string, string> $info */
    private function answer(array $info, int $code = 200, string $package = 'the package'): void
    {
        $GLOBALS['wordpress'] = ['code' => $code, 'body' => json_encode($info), 'package' => $package];
    }

    private function call(string $function, mixed ...$arguments): mixed
    {
        $name = 'ThreadSafeConnector\\' . $function;
        self::assertTrue(is_callable($name));

        return $name(...$arguments);
    }

    private function download(string $plugin = self::FILE, string $package = self::PACKAGE): mixed
    {
        return $this->call('verified_download', false, $package, null, ['plugin' => $plugin]);
    }

    private function errorOf(mixed $result): string
    {
        self::assertIsObject($result);

        return (string) (get_object_vars($result)['message'] ?? '');
    }

    public function testTheDetailsComeFromTheUpdateAddress(): void
    {
        $details = $this->call('plugin_details', false, 'plugin_information', (object) ['slug' => 'threadsafe-connector']);

        self::assertIsObject($details);
        self::assertSame(['9.0.0', self::PACKAGE, ['changelog' => '<p>New.</p>']], [get_object_vars($details)['version'], get_object_vars($details)['download_link'], get_object_vars($details)['sections']]);
    }

    public function testTheDetailsOfAnythingElseAreLeftAlone(): void
    {
        self::assertFalse($this->call('plugin_details', false, 'plugin_information', (object) ['slug' => 'another']));
        self::assertFalse($this->call('plugin_details', false, 'query_plugins', (object) ['slug' => 'threadsafe-connector']));
        $this->answer([], 404);
        self::assertFalse($this->call('plugin_details', false, 'plugin_information', (object) ['slug' => 'threadsafe-connector']));
    }

    public function testAPackageWithTheRightChecksumIsHandedOn(): void
    {
        $file = $this->download();

        self::assertIsString($file);
        self::assertStringEqualsFile($file, 'the package');
        unlink($file);
    }

    public function testAPackageWithAnotherChecksumIsRefusedAndRemoved(): void
    {
        $this->answer(['package' => self::PACKAGE, 'sha256' => hash('sha256', 'the package')], 200, 'something else');

        self::assertSame('The downloaded file does not match its checksum.', $this->errorOf($this->download()));
        self::assertFileDoesNotExist($GLOBALS['wordpress']['downloaded']);
    }

    public function testWithoutAChecksumForThisPackageNothingIsDownloaded(): void
    {
        $expected = 'The checksum of this update is not available. Check for updates again.';

        self::assertSame($expected, $this->errorOf($this->download(self::FILE, self::PACKAGE . '?other')));
        $this->answer(['package' => self::PACKAGE]);
        self::assertSame($expected, $this->errorOf($this->download()));
        $this->answer([], 500);
        self::assertSame($expected, $this->errorOf($this->download()));
        self::assertArrayNotHasKey('downloaded', $GLOBALS['wordpress']);
    }

    public function testOtherPackagesAreLeftToWordPress(): void
    {
        self::assertFalse($this->download('another/another.php'));
        self::assertFalse($this->call('verified_download', false, self::PACKAGE, null));
        self::assertSame('/tmp/theirs', $this->call('verified_download', '/tmp/theirs', self::PACKAGE, null, ['plugin' => self::FILE]));
    }
}
