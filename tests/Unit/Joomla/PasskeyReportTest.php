<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Joomla;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Core\NoticeLevel;
use ThreadSafe\Joomla\PasskeyReport;
use ThreadSafe\Replace\DomainMapping;

final class PasskeyReportTest extends TestCase
{
    public function testTheHostChangesOnlyWithAMappingToAnotherHostName(): void
    {
        self::assertNull(PasskeyReport::hostChange([]), 'no mapping: the restore stays on its domain');
        self::assertSame(['old.example.org', 'new.example.org'], PasskeyReport::hostChange([new DomainMapping('old.example.org', 'new.example.org')]));
        self::assertNull(PasskeyReport::hostChange([new DomainMapping('example.org', 'example.org:8080')]), 'a port alone keeps the host');
        self::assertSame(['www.example.org', 'example.org'], PasskeyReport::hostChange([new DomainMapping('www.example.org', 'example.org')]), '"www." is another host');
    }

    public function testTheAccountsWithAPasskeyAndTheirOtherFactors(): void
    {
        $accounts = PasskeyReport::accounts([
            ['user' => 'editor', 'method' => 'backupcodes'],
            ['user' => 'admin', 'method' => 'webauthn'],
            ['user' => 'editor', 'method' => 'webauthn'],
            ['user' => 'admin', 'method' => 'backupcodes'],
            ['user' => 'admin', 'method' => 'totp'],
            ['user' => 'admin', 'method' => 'webauthn'],
            ['user' => 'writer', 'method' => 'totp'],
            ['user' => 'writer', 'method' => 'backupcodes'],
            ['user' => 'lone', 'method' => 'webauthn'],
        ]);

        self::assertSame(['admin' => ['totp', 'backupcodes'], 'editor' => ['backupcodes'], 'lone' => []], $accounts, 'an account without a passkey is not named');
    }

    public function testTheReportNamesEveryAccountAndItsWayIn(): void
    {
        $notices = PasskeyReport::notices([
            ['user' => 'admin', 'method' => 'webauthn'],
            ['user' => 'admin', 'method' => 'totp'],
            ['user' => 'admin', 'method' => 'email'],
            ['user' => 'admin', 'method' => 'backupcodes'],
            ['user' => 'editor', 'method' => 'webauthn'],
            ['user' => 'editor', 'method' => 'backupcodes'],
        ], 0, 'old.example.org', 'new.example.org');

        self::assertCount(1, $notices);
        self::assertSame(NoticeLevel::Warning, $notices[0]->level);
        self::assertSame(
            '2 accounts use a passkey as a second factor; passkeys do not work under "new.example.org" (they belong to "old.example.org"). '
            . '"admin": also a code by email, TOTP and emergency codes. "editor": only emergency codes; this account cannot log in without them. '
            . 'Log in with your password and another factor; or restore again with your user name in "Remove the passkeys of" (--mfa-reset on the command line), and your passkeys are removed in the copy.',
            $notices[0]->message,
        );
    }

    public function testAnAccountWithNothingButAPasskeyCannotLogIn(): void
    {
        $notices = PasskeyReport::notices([['user' => 'lone', 'method' => 'webauthn']], 0, 'a.example', 'b.example');

        self::assertStringContainsString('1 account uses a passkey', $notices[0]->message);
        self::assertStringContainsString('"lone": no other factor; this account cannot log in.', $notices[0]->message);
    }

    public function testThePasswordlessLoginGetsOneLineAndNobodyNothing(): void
    {
        self::assertSame([], PasskeyReport::notices([['user' => 'writer', 'method' => 'totp']], 0, 'a.example', 'b.example'), 'no passkey, no word');

        $notices = PasskeyReport::notices([], 3, 'a.example', 'b.example');
        self::assertCount(1, $notices);
        self::assertSame(NoticeLevel::Info, $notices[0]->level);
        self::assertSame('3 passkeys of the passwordless login do not work under "b.example"; the password does.', $notices[0]->message);
        self::assertStringContainsString('1 passkey of the passwordless login does not', PasskeyReport::notices([], 1, 'a.example', 'b.example')[0]->message);
    }
}
