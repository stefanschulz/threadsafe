<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PDO;
use ThreadSafe\Archive\ZipReader;
use ThreadSafe\Backup\BackupName;
use ThreadSafe\Backup\BackupRun;
use ThreadSafe\Backup\Manifest;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Engine\Executor;
use ThreadSafe\Engine\RunStatus;
use ThreadSafe\Engine\RunStore;
use ThreadSafe\Plugin\PluginRegistry;
use ThreadSafe\Profile\ConnectionTest;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Restore\RestoreRun;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Storage\LocalStorage;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * A database that holds the tables of a site (with its prefix) and others: a backup takes all of them and names the others,
 * unless the profile asks for the prefixed ones only, and then views and triggers go the same way.
 */
final class TablePrefixBackupTest extends IntegrationTestCase
{
    use TempDirectory;

    private PDO $admin;

    /** @var list<string> */
    private array $databases = [];

    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = new PDO('mysql:host=db;charset=utf8mb4', 'root', self::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->base = $this->tempDirectory();
        mkdir($this->base . '/site');
        file_put_contents($this->base . '/site/index.php', '<?php echo 1;');
    }

    protected function tearDown(): void
    {
        foreach ($this->databases as $database) {
            $this->admin->exec("DROP DATABASE IF EXISTS `$database`");
        }
        $this->cleanUpTempDirectories();
    }

    public function testEveryTableIsBackedUpByDefaultAndTheOthersAreNamed(): void
    {
        $source = $this->sharedDatabase();

        [$entries, $manifest] = $this->backup($source, false);

        self::assertSame(['db/0001_jos_orders.sql', 'db/0002_posts.sql', 'db/_triggers.sql', 'db/_views.sql'], $entries);
        self::assertSame(['jos_open', 'jos_orders'], $manifest->database['tablesWithoutPrefix'] ?? null);
        self::assertFalse($manifest->database['prefixTablesOnly'] ?? null);
        self::assertStringContainsString('do not begin with "wp_" and are part of the backup: jos_open, jos_orders', $this->profileTest($source, false));
    }

    public function testWithTheSettingOnlyTheTablesViewsAndTriggersWithThePrefixAreInTheBackup(): void
    {
        $source = $this->sharedDatabase();

        [$entries, $manifest, $archive] = $this->backup($source, true);

        self::assertSame(['db/0001_posts.sql', 'db/_triggers.sql', 'db/_views.sql'], $entries);
        self::assertSame(1, $manifest->counts['tables']);
        self::assertSame(['jos_open', 'jos_orders'], $manifest->database['tablesWithoutPrefix'] ?? null);
        self::assertTrue($manifest->database['prefixTablesOnly'] ?? null);
        self::assertStringContainsString('are left out of the backup: jos_open, jos_orders', $this->profileTest($source, true));

        // what is in it restores by itself: no view or trigger misses a table
        $copy = $this->newDatabase('copy');
        $executor = new Executor(new RunStore($this->base . '/runs'), new RestoreRun(PluginRegistry::load()), static fn (): Budget => Budget::unlimited());
        $run = $executor->start(['archive' => $archive, 'root' => $this->base . '/restored', 'work' => $this->base . '/work', 'settings' => ['selfTest' => false, 'database' => $this->database($copy)]]);
        self::assertSame(RunStatus::Finished, $executor->execute($run->id)->status);
        self::assertSame(
            ['wp_latest', 'wp_posts'],
            $this->admin->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$copy' ORDER BY 1")?->fetchAll(PDO::FETCH_COLUMN),
        );
        self::assertSame(['wp_fill'], $this->admin->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '$copy'")?->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testAPrefixThatNoTableHasStopsTheBackupWhenOnlyThoseAreWanted(): void
    {
        $source = $this->sharedDatabase();

        $report = $this->profileTest($source, true, 'typo_');

        self::assertStringContainsString('No table begins with "typo_"', $report);
    }

    private function sharedDatabase(): string
    {
        $name = $this->newDatabase('shared');
        foreach (['wp_posts', 'jos_orders'] as $table) {
            $this->admin->exec("CREATE TABLE `$name`.$table (id INT NOT NULL PRIMARY KEY, note VARCHAR(20) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->admin->exec("INSERT INTO `$name`.$table (id) VALUES (1)");
        }
        $this->admin->exec("CREATE VIEW `$name`.wp_latest AS SELECT id FROM `$name`.wp_posts");
        $this->admin->exec("CREATE VIEW `$name`.jos_open AS SELECT id FROM `$name`.jos_orders");
        // unqualified: the server keeps the statement as it was written, and a database name in it would travel with the trigger
        $this->admin->exec("USE `$name`");
        $this->admin->exec("CREATE TRIGGER wp_fill BEFORE INSERT ON wp_posts FOR EACH ROW SET NEW.note = 'x'");
        $this->admin->exec("CREATE TRIGGER jos_fill BEFORE INSERT ON jos_orders FOR EACH ROW SET NEW.note = 'x'");

        return $name;
    }

    private function newDatabase(string $purpose): string
    {
        $name = 'threadsafe_prefix_' . $purpose . '_' . bin2hex(random_bytes(3));
        $this->admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
        $this->databases[] = $name;

        return $name;
    }

    private function profile(string $database, bool $prefixOnly, string $prefix = 'wp_'): SiteProfile
    {
        return SiteProfile::fromArray([
            'id' => 'shop', 'type' => 'generic', 'path' => $this->base . '/site', 'storage' => $this->base . '/storage',
            'database' => $this->database($database, $prefix), 'prefixTablesOnly' => $prefixOnly,
        ]);
    }

    /** @return array{list<string>, Manifest, string} the database entries of the archive, the manifest, the first part */
    private function backup(string $database, bool $prefixOnly): array
    {
        $data = $this->base . '/data';
        $profiles = new ProfileStore($data . '/profiles');
        $profiles->save($this->profile($database, $prefixOnly));
        $executor = new Executor(new RunStore($data . '/runs'), new BackupRun($profiles, PluginRegistry::load(), $data), static fn (): Budget => Budget::unlimited());
        $run = $executor->execute($executor->start(['profile' => 'shop'])->id);
        $name = BackupName::parse((string) ($run->state['result']['backup'] ?? ''));
        self::assertNotNull($name);
        $archive = (new BackupCatalog(new LocalStorage($this->base . '/storage')))->archiveParts($name)[0];

        $reader = ZipReader::open($archive);
        $entries = [];
        $manifest = null;
        foreach ($reader->entries() as $entry) {
            if (str_starts_with($entry->name, 'db/')) {
                $entries[] = $entry->name;
            }
            if ($entry->name === Manifest::ENTRY) {
                $manifest = Manifest::fromJson($reader->contents($entry));
            }
        }
        self::assertNotNull($manifest);
        sort($entries);

        return [$entries, $manifest, $archive];
    }

    private function profileTest(string $database, bool $prefixOnly, string $prefix = 'wp_'): string
    {
        $report = (new ConnectionTest(PluginRegistry::load(), $this->base . '/data'))->run($this->profile($database, $prefixOnly, $prefix));

        return implode("\n", array_map(static fn (object $check): string => $check->message, $report->checks));
    }

    /** @return array<string, mixed> */
    private function database(string $name, string $prefix = 'wp_'): array
    {
        return ['host' => 'db', 'port' => 3306, 'name' => $name, 'user' => 'root', 'password' => self::password(), 'prefix' => $prefix, 'driver' => 'pdo'];
    }

    private static function password(): string
    {
        $password = getenv('DB_ROOT_PASSWORD');

        return $password === false || $password === '' ? 'prestashop' : $password;
    }
}
