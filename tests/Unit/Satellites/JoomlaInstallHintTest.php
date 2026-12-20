<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Satellites;

use PHPUnit\Framework\TestCase;

/** The install script of the Joomla component shows the way to its page, and only in the administrator. */
final class JoomlaInstallHintTest extends TestCase
{
    private function shown(bool $administrator): string
    {
        $script = dirname(__DIR__, 3) . '/satellites/joomla/com_threadsafeconnector/script.php';
        $code = 'namespace Joomla\CMS { class Factory { static function getApplication() { return new class { '
            . 'function isClient($name) { return ' . var_export($administrator, true) . ' && $name === "administrator"; } }; } } } '
            . 'namespace { define("_JEXEC", 1); require ' . var_export($script, true) . '; '
            . '$method = new ReflectionMethod("Com_ThreadsafeconnectorInstallerScript", "showWayToThePage"); '
            . '$method->invoke(new Com_ThreadsafeconnectorInstallerScript()); }';

        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
    }

    public function testTheInstallerShowsAButtonToThePage(): void
    {
        self::assertStringContainsString('href="index.php?option=com_threadsafeconnector"', $this->shown(true));
        self::assertSame('', $this->shown(false), 'an installation in a shell prints nothing');
    }
}
