<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Joomla;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Core\Change;
use ThreadSafe\Core\Context;
use ThreadSafe\Core\NoticeLevel;
use ThreadSafe\Joomla\Steps\RemovePasskeys;
use ThreadSafe\Joomla\Steps\ReportPasskeys;
use ThreadSafe\Replace\DomainMapping;
use ThreadSafe\Tests\Support\FakeConnection;
use ThreadSafe\Tests\Support\JoomlaSite;
use ThreadSafe\Tests\Support\TempDirectory;

/** The plan of {@see RemovePasskeys} from the answers of the database; the deletion itself is proven against a real one (JoomlaPasskeyReportTest). */
final class RemovePasskeysTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testWithoutAnAccountNamedNothingIsAskedOrPlanned(): void
    {
        $plan = (new RemovePasskeys())->plan($this->context(null, [], $log));

        self::assertSame([], $plan->changes());
        self::assertSame([], $plan->notices());
        self::assertSame([], $log, 'no query');
    }

    public function testThePasskeysGoAndTheOtherFactorsStay(): void
    {
        $plan = (new RemovePasskeys())->plan($this->context('admin', [['method' => 'webauthn', 'n' => 2], ['method' => 'totp', 'n' => 1], ['method' => 'backupcodes', 'n' => 1]], $log));

        self::assertSame(['the passkeys of the account "Admin" (id 42)'], array_map(static fn (Change $c): string => $c->description, $plan->changes()));
        self::assertSame(2, $plan->changes()[0]->count);
        self::assertSame('"Admin" logs in with the password and the other factors of the account.', $plan->notices()[0]->message);
    }

    public function testWhenNoOtherFactorIsLeftTheEmergencyCodesGoToo(): void
    {
        $plan = (new RemovePasskeys())->plan($this->context('admin', [['method' => 'webauthn', 'n' => 1], ['method' => 'backupcodes', 'n' => 1]], $log));

        self::assertCount(2, $plan->changes());
        self::assertStringContainsString('the emergency codes of the account "Admin"', $plan->changes()[1]->description);
        self::assertStringContainsString('logs in with the password alone', $plan->notices()[0]->message);
    }

    public function testAnUnknownAccountOrOneWithoutPasskeysIsAWarningAndChangesNothing(): void
    {
        $unknown = (new RemovePasskeys())->plan($this->context('ghost', null, $log));
        self::assertSame([], $unknown->changes());
        self::assertSame(NoticeLevel::Warning, $unknown->notices()[0]->level);
        self::assertSame('There is no account "ghost"; no passkeys were removed.', $unknown->notices()[0]->message);

        $without = (new RemovePasskeys())->plan($this->context('admin', [['method' => 'totp', 'n' => 1]], $log));
        self::assertSame([], $without->changes());
        self::assertSame('The account "Admin" has no passkey as a second factor; nothing was removed.', $without->notices()[0]->message);
    }

    public function testTheReportLeavesOutTheAccountWhosePasskeysAreRemoved(): void
    {
        $root = $this->tempDirectory();
        JoomlaSite::build($root);
        $db = FakeConnection::with([
            '~information_schema~' => [['n' => '1']],
            '~JOIN~' => [['user_name' => 'Admin', 'method' => 'webauthn'], ['user_name' => 'editor', 'method' => 'webauthn']],
            '~COUNT~' => [['n' => '0']],
        ], 'joom_');
        $context = JoomlaSite::context($root, [new DomainMapping('old.example', 'new.example')], connection: $db, options: ['mfaReset' => 'admin']);

        $notices = (new ReportPasskeys())->plan($context)->notices();

        self::assertStringStartsWith('1 account uses a passkey', $notices[0]->message);
        self::assertStringNotContainsString('Admin', $notices[0]->message);
    }

    /**
     * @param list<array{method: string, n: int}>|null $records null: no such account
     *
     * @param list<string>|null $log
     *
     * @param-out list<string> $log
     */
    private function context(?string $user, ?array $records, ?array &$log): Context
    {
        $root = $this->tempDirectory();
        JoomlaSite::build($root);
        $db = FakeConnection::with([
            '~information_schema~' => [['n' => '1']],
            '~FROM `joom_users`~' => $records === null ? [] : [['id' => '42', 'username' => 'Admin']],
            '~GROUP BY~' => $records ?? [],
        ], 'joom_', $log);

        return JoomlaSite::context($root, connection: $db, options: $user === null ? [] : ['mfaReset' => $user]);
    }
}
