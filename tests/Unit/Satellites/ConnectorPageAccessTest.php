<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Satellites;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * The access check of the pages of the Joomla component and of the PrestaShop module. The file that makes it is run as a real PHP process, with stand-ins
 * for the few classes of the CMS it asks and for the page behind it.
 */
final class ConnectorPageAccessTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function php(string $script): string
    {
        $file = $this->tempDirectory() . '/run.php';
        file_put_contents($file, "<?php\n" . $script);
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output);

        return implode("\n", $output);
    }

    /**
     * @param list<array{string, string|null}> $rights the pairs of action and asset that the user has
     */
    private function joomla(array $rights): string
    {
        $admin = (string) realpath($this->tempDirectory());
        mkdir($admin . '/includes');
        copy(dirname(__DIR__, 3) . '/satellites/joomla/com_threadsafeconnector/admin/threadsafeconnector.php', $admin . '/threadsafeconnector.php');
        file_put_contents($admin . '/includes/connector.php', '<?php class ThreadSafeConnectorJoomla { public static function problem() { return null; } public static function agent() { return new stdClass(); } }');
        file_put_contents($admin . '/includes/page.php', '<?php namespace ThreadSafeConnectorJoomlaPage; function render($agent) { return "THE PAGE"; }');

        return $this->php('namespace Joomla\CMS {
            class Factory {
                public static function getApplication() {
                    return new class {
                        public function getIdentity() {
                            return new class {
                                public function authorise($action, $asset = null) { return in_array([$action, $asset], ' . var_export($rights, true) . ', true); }
                            };
                        }
                    };
                }
            }
        }
        namespace {
            define("_JEXEC", 1);
            try { require ' . var_export($admin . '/threadsafeconnector.php', true) . '; } catch (RuntimeException $e) { echo "refused " . $e->getCode(); }
        }');
    }

    /** @return iterable<string, array{list<array{string, string|null}>}> */
    public static function otherRights(): iterable
    {
        yield 'set 1' => [[]];
        yield 'set 2' => [[['core.manage', 'com_threadsafeconnector']]];
        yield 'set 3' => [[['core.manage', 'com_threadsafeconnector'], ['core.admin', 'com_threadsafeconnector'], ['core.options', 'com_threadsafeconnector']]];
    }

    /**
     * @param list<array{string, string|null}> $rights
     */
    #[DataProvider('otherRights')]
    public function testTheJoomlaPageWithOtherRights(array $rights): void
    {
        self::assertSame('refused 403', $this->joomla($rights));
    }

    public function testTheJoomlaPageOpensForASuperUser(): void
    {
        self::assertSame('THE PAGE', $this->joomla([['core.admin', null], ['core.manage', 'com_threadsafeconnector']]));
    }

    private function prestashop(string $employee): string
    {
        $modules = (string) realpath($this->tempDirectory()) . '/modules';
        $module = $modules . '/threadsafeconnector';
        mkdir($module . '/includes', 0777, true);
        copy(dirname(__DIR__, 3) . '/satellites/prestashop/threadsafeconnector/threadsafeconnector.php', $module . '/threadsafeconnector.php');
        file_put_contents($module . '/includes/page.php', '<?php namespace ThreadSafeConnectorShop; function render($agent, $archives, $store) { return "THE PAGE"; }');

        return $this->php('namespace ThreadSafe\Web {
            class AgentPlugin { public function __construct(...$arguments) {} }
        }
        namespace {
            define("_PS_VERSION_", "9.0.0");
            define("_PS_ROOT_DIR_", ' . var_export(dirname($modules), true) . ');
            define("_PS_MODULE_DIR_", ' . var_export($modules . '/', true) . ');
            class Configuration { public static function get($key) { return "0"; } }
            #[AllowDynamicProperties]
            class Module {
                protected $context;
                public function __construct() { $this->context = new stdClass(); $this->context->employee = ' . $employee . '; }
                protected function l($text) { return $text; }
                protected function trans($text, $parameters = [], $domain = null) { return $text; }
            }
            require ' . var_export($module . '/threadsafeconnector.php', true) . ';
            echo (new Threadsafeconnector())->getContent();
        }');
    }

    public function testThePrestaShopPageWithAnotherProfile(): void
    {
        $output = $this->prestashop('new class { public function isSuperAdmin() { return false; } }');

        self::assertStringContainsString('Only an employee with the profile SuperAdmin', $output);
        self::assertStringNotContainsString('THE PAGE', $output);
    }

    public function testThePrestaShopPageWithoutAnEmployee(): void
    {
        $output = $this->prestashop('null');

        self::assertStringContainsString('Only an employee with the profile SuperAdmin', $output);
        self::assertStringNotContainsString('THE PAGE', $output);
    }

    public function testThePrestaShopPageOpensForASuperAdmin(): void
    {
        self::assertSame('THE PAGE', $this->prestashop('new class { public function isSuperAdmin() { return true; } }'));
    }
}
