<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Web\DoorHint;

/**
 * The hint of the page of the Joomla component when the web server answers 403 on the door: which security extension is on the site, and what to
 * release where (found on a site with HTProtect, docs/CONNECTOR.md section 2).
 */
final class DoorHintTest extends TestCase
{
    private const string PATH = 'components/com_threadsafeconnector/agent.php';

    public function testAnExtensionIsFoundByItsRowAndByItsNameInTheHtaccess(): void
    {
        self::assertSame([], DoorHint::found([], "RewriteEngine On\n"));
        self::assertSame([DoorHint::HTPROTECT], DoorHint::found(['com_htprotect'], ''));
        self::assertSame([DoorHint::HTPROTECT], DoorHint::found([], "# BEGIN HTProtect\nRewriteRule ^ - [F]\n# END HTProtect\n"));
        self::assertSame([DoorHint::ADMIN_TOOLS], DoorHint::found(['com_admintools'], ''));
        self::assertSame([DoorHint::ADMIN_TOOLS], DoorHint::found([], "### Admin Tools Professional .htaccess Maker\n"));
        self::assertSame([DoorHint::HTPROTECT, DoorHint::ADMIN_TOOLS], DoorHint::found(['plg_system_htprotect', 'com_admintools'], ''));
    }

    public function testTheHintNamesTheFileToReleaseAndTheWayInTheExtensionThatWasFound(): void
    {
        $htprotect = DoorHint::forbidden([DoorHint::HTPROTECT], self::PATH);
        self::assertStringContainsString('(403)', $htprotect);
        self::assertStringContainsString('Einzeldateien direkt freigeben', $htprotect);
        self::assertStringContainsString(self::PATH, $htprotect);
        self::assertStringNotContainsString('Admin Tools', $htprotect);
        self::assertStringContainsString('only that file', $htprotect, 'the tool next to the door stays closed');

        $tools = DoorHint::forbidden([DoorHint::ADMIN_TOOLS], self::PATH);
        self::assertStringContainsString('.htaccess Maker', $tools);
        self::assertStringNotContainsString('HTProtect', $tools);

        $none = DoorHint::forbidden([], self::PATH);
        self::assertStringContainsString('No security extension was found', $none);
        self::assertStringContainsString('error log of the web server', $none);
    }
}
