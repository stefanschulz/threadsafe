<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use ThreadSafe\Core\Notice;
use ThreadSafe\Database\Connection;
use ThreadSafe\Database\DatabaseSettings;
use ThreadSafe\Joomla\Steps\RemovePasskeys;
use ThreadSafe\Joomla\Steps\ReportPasskeys;
use ThreadSafe\Replace\DomainMapping;
use ThreadSafe\Tests\Support\JoomlaSite;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * The query of {@see ReportPasskeys} against the real tables of Joomla 6 (docs/PHASE18.md, work package 1): a scratch database gets the
 * structure of `#__users`, `#__user_mfa`, `#__extensions` and `#__webauthn_credentials` of the seeded site, its extensions, and accounts with
 * records written here (the step reads only the method and the account, so the options need not be real ones).
 */
#[Group('joomla')]
final class JoomlaPasskeyReportTest extends IntegrationTestCase
{
    use TempDirectory;

    private const string SOURCE = 'joomla6';

    private const string SCRATCH = 'joomla_passkeys';

    private ?PDO $admin = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = new PDO('mysql:host=db;charset=utf8mb4', 'root', getenv('DB_ROOT_PASSWORD') ?: 'prestashop', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if ((int) self::scalar($this->admin, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . self::SOURCE . "' AND TABLE_NAME = 'joom_user_mfa'") === 0) {
            self::markTestSkipped('The Joomla 6 site of the stack is not seeded (tests/stack/seed-joomla.sh).');
        }
        $this->admin->exec('DROP DATABASE IF EXISTS ' . self::SCRATCH);
        $this->admin->exec('CREATE DATABASE ' . self::SCRATCH . ' CHARACTER SET utf8mb4');
        foreach (['users', 'user_mfa', 'extensions', 'webauthn_credentials'] as $table) {
            $this->admin->exec('CREATE TABLE ' . self::SCRATCH . ".joom_$table LIKE " . self::SOURCE . ".joom_$table");
        }
        $this->admin->exec('INSERT INTO ' . self::SCRATCH . '.joom_extensions SELECT * FROM ' . self::SOURCE . '.joom_extensions');
    }

    protected function tearDown(): void
    {
        $this->admin?->exec('DROP DATABASE IF EXISTS ' . self::SCRATCH);
        $this->cleanUpTempDirectories();
    }

    public function testTheAccountsWithAPasskeyAreReportedOnAnotherHostAndNothingOnTheSame(): void
    {
        $this->account(1, 'admin', ['webauthn', 'totp', 'backupcodes']);
        $this->account(2, 'editor', ['webauthn', 'backupcodes']);
        $this->account(3, 'writer', ['totp', 'backupcodes']);
        $this->account(4, 'nobody', []);
        $this->account(5, 'fixedonly', ['webauthn', 'fixed', 'backupcodes']); // "fixed" is switched off in a new Joomla: not a way in
        $this->insert('INSERT INTO joom_webauthn_credentials (id, user_id, label, credential) VALUES (?, ?, ?, ?), (?, ?, ?, ?)', ['c1', 'h1', 'Phone', '{}', 'c2', 'h2', 'Key', '{}']);
        $db = Connection::open(new DatabaseSettings('db', 3306, self::SCRATCH, 'root', getenv('DB_ROOT_PASSWORD') ?: 'prestashop', 'joom_'));
        $root = $this->tempDirectory();
        JoomlaSite::build($root);

        $same = (new ReportPasskeys())->plan(JoomlaSite::context($root, connection: $db));
        $other = (new ReportPasskeys())->plan(JoomlaSite::context($root, [new DomainMapping('old.example.org', 'new.example.org:8443')], connection: $db));

        self::assertSame([], $same->notices(), 'the same host: passkeys work, nothing to say');
        $messages = array_map(static fn (Notice $notice): string => $notice->message, $other->notices());
        self::assertCount(2, $messages);
        self::assertStringStartsWith('3 accounts use a passkey as a second factor; passkeys do not work under "new.example.org" (they belong to "old.example.org").', $messages[0]);
        self::assertStringContainsString('"admin": also TOTP and emergency codes.', $messages[0]);
        self::assertStringContainsString('"editor": only emergency codes;', $messages[0]);
        self::assertStringContainsString('"fixedonly": only emergency codes;', $messages[0], 'a method that is switched off is not counted');
        self::assertStringNotContainsString('writer', $messages[0]);
        self::assertSame('2 passkeys of the passwordless login do not work under "new.example.org"; the password does.', $messages[1]);
        self::assertSame(5, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM joom_users'), 'nothing changed');
        self::assertSame(10, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM joom_user_mfa'));
    }

    public function testThePasskeysOfTheOneAccountNamedAreRemovedInTheCopyAndNothingElse(): void
    {
        $this->account(1, 'admin', ['webauthn', 'webauthn', 'totp', 'backupcodes']);
        $this->account(2, 'editor', ['webauthn', 'backupcodes']);
        $this->account(3, 'writer', ['webauthn', 'totp', 'backupcodes']);
        $root = $this->tempDirectory();
        JoomlaSite::build($root);

        $admin = $this->removePasskeys($root, 'ADMIN'); // the tables of Joomla compare user names without case
        self::assertSame(2, $admin);
        self::assertSame(['totp', 'backupcodes'], $this->methods(1), 'the other factors of the account stay');
        self::assertSame(['webauthn', 'backupcodes'], $this->methods(2), 'other accounts are not touched');
        self::assertSame(['webauthn', 'totp', 'backupcodes'], $this->methods(3));

        self::assertSame(2, $this->removePasskeys($root, 'editor'), 'the passkey and, with no other factor left, the emergency codes');
        self::assertSame([], $this->methods(2));

        self::assertSame(0, $this->removePasskeys($root, 'ghost'), 'an unknown account changes nothing');
        self::assertSame(0, $this->removePasskeys($root, 'admin'), 'nor does one without passkeys');
        self::assertSame(5, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM joom_user_mfa'));
    }

    /** Plans and applies the step for $user and returns what it applied. */
    private function removePasskeys(string $root, string $user): int
    {
        $db = Connection::open(new DatabaseSettings('db', 3306, self::SCRATCH, 'root', getenv('DB_ROOT_PASSWORD') ?: 'prestashop', 'joom_'));
        $context = JoomlaSite::context($root, [new DomainMapping('old.example.org', 'new.example.org')], connection: $db, options: ['mfaReset' => $user]);
        $step = new RemovePasskeys();

        return $step->apply($context, $step->plan($context))->applied;
    }

    /** @return list<string> the methods of the account, in the order they were written */
    private function methods(int $id): array
    {
        $statement = $this->db()->query("SELECT method FROM joom_user_mfa WHERE user_id = $id ORDER BY id");
        self::assertNotFalse($statement);

        return array_values(array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param list<string> $methods */
    private function account(int $id, string $name, array $methods): void
    {
        $this->insert(
            'INSERT INTO joom_users (id, name, username, email, password, block, sendEmail, registerDate, params) VALUES (?, ?, ?, ?, ?, 0, 0, NOW(), ?)',
            [$id, $name, $name, "$name@example.org", 'x', '{}'],
        );
        foreach ($methods as $method) {
            $this->insert('INSERT INTO joom_user_mfa (user_id, title, method, options, created_on) VALUES (?, ?, ?, ?, NOW())', [$id, $method, $method, '###AES128###not-read']);
        }
    }

    /** @param list<scalar> $parameters */
    private function insert(string $sql, array $parameters): void
    {
        $this->db()->prepare($sql)->execute($parameters);
    }

    private function db(): PDO
    {
        return new PDO('mysql:host=db;dbname=' . self::SCRATCH . ';charset=utf8mb4', 'root', getenv('DB_ROOT_PASSWORD') ?: 'prestashop', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
