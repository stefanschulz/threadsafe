<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ThreadSafe\Backup\BackupName;
use ThreadSafe\Backup\BackupRun;
use ThreadSafe\Core\NullLogger;
use ThreadSafe\Core\Context;
use ThreadSafe\Core\ExitCode;
use ThreadSafe\Core\FileJournal;
use ThreadSafe\Core\TickedRunner;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Engine\Executor;
use ThreadSafe\Engine\RunStatus;
use ThreadSafe\Engine\RunStore;
use ThreadSafe\Plugin\PluginRegistry;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Restore\RestoreException;
use ThreadSafe\Restore\RestoreRun;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Storage\LocalStorage;
use ThreadSafe\Tests\Support\JoomlaSite;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * A live site and a restored copy of it in one database, told apart by the table prefix (docs/RESTORE.md): the adaptation
 * rewrites the tables the restore imported and nothing else, so the live site keeps every row as it was.
 */
final class SharedDatabaseRestoreTest extends IntegrationTestCase
{
    use TempDirectory;

    private PDO $admin;

    private string $database = '';

    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = new PDO('mysql:host=db;charset=utf8mb4', 'root', self::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->base = $this->tempDirectory();
        $this->database = 'threadsafe_shared_' . bin2hex(random_bytes(3));
        $this->admin->exec("CREATE DATABASE `{$this->database}` CHARACTER SET utf8mb4");
        $this->admin->exec("USE `{$this->database}`");
    }

    protected function tearDown(): void
    {
        if ($this->database !== '') {
            $this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
        }
        $this->cleanUpTempDirectories();
    }

    /** @return iterable<string, array{string}> */
    public static function types(): iterable
    {
        yield 'generic' => ['generic'];
        yield 'wordpress' => ['wordpress'];
        yield 'joomla' => ['joomla'];
        yield 'prestashop9' => ['prestashop9'];
    }

    /** The live site is `wp_`, the copy `wp_stage_`: a name that begins with the live prefix. */
    #[DataProvider('types')]
    public function testACopyInTheSameDatabaseLeavesTheLiveSiteAlone(string $type): void
    {
        $archive = $this->liveSite($type, 'wp_');
        $live = $this->checksums('wp_');

        $final = $this->restore($archive, 'wp_stage_');

        self::assertSame(RunStatus::Finished, $final);
        self::assertSame($live, array_diff_key($this->checksums('wp_'), $this->checksums('wp_stage_')), 'no table of the live site was changed');
        $copy = $this->contents('wp_stage_');
        self::assertStringContainsString('stage.example', $copy, 'the copy is moved to its new address');
        self::assertStringNotContainsString('live.example', $copy, 'and nothing of the copy keeps the old one');
    }

    /**
     * The other way round the copy's prefix `wp_` also covers the live site's `wp_stage_`: the preflight refuses, and nothing
     * is written.
     */
    #[DataProvider('types')]
    public function testACopyWhosePrefixCoversTheLiveSiteIsRefused(string $type): void
    {
        $archive = $this->liveSite($type, 'wp_stage_');
        $live = $this->checksums('wp_stage_');

        try {
            $this->restore($archive, 'wp_');
            self::fail('The restore should have been refused.');
        } catch (RestoreException $e) {
            self::assertSame(ExitCode::GuardFailed, $e->exitCode);
        }
        self::assertSame($live, $this->checksums('wp_'), 'no table was added or changed');
    }

    /**
     * The adaptation of a restore rewrites what was imported: the prefix `wp_` of this copy would also match the tables of a
     * site `wp_stage_` in the same database.
     */
    #[DataProvider('types')]
    public function testTheImportedTablesLimitTheReplacementNotThePrefix(string $type): void
    {
        $site = $this->makeSite($type, 'wp_');
        $imported = $this->tables('wp_');
        $this->table('wp_stage_notes', 'id INT NOT NULL PRIMARY KEY, body TEXT NOT NULL');
        $this->insert('wp_stage_notes', [1, 'http://live.example/']);
        $before = $this->checksums('wp_stage_');

        $report = $this->adapt($type, $site, $imported);

        self::assertSame($before, $this->checksums('wp_stage_'));
        self::assertStringNotContainsString('live.example', $this->contents('wp_', 'wp_stage_'));
        self::assertStringNotContainsString('wp_stage_notes', $report, 'what was not imported is not even looked at');
    }

    /** A migration has no list of tables: it rewrites those of the site's prefix and reports the others that hold the old domain. */
    #[DataProvider('types')]
    public function testAMigrationRewritesTheTablesOfThePrefixAndReportsTheOthers(string $type): void
    {
        $site = $this->makeSite($type, 'wp_');
        $this->table('crm_notes', 'id INT NOT NULL PRIMARY KEY, body TEXT NOT NULL');
        $this->insert('crm_notes', [1, 'http://live.example/']);
        $before = $this->checksums('crm_');

        $report = $this->adapt($type, $site, null);

        self::assertSame($before, $this->checksums('crm_'));
        self::assertStringNotContainsString('live.example', $this->contents('wp_'));
        self::assertStringContainsString('stage.example', $this->contents('wp_'));
        self::assertMatchesRegularExpression('/1 row\(s\) mention the domain, but the name of the table does not begin with the table prefix[^"]*"[^}]*crm_notes/', $report);
    }

    public function testTheDomainIsReplacedInASystemVersionedTable(): void
    {
        $version = (string) $this->admin->query('SELECT VERSION()')?->fetchColumn();
        if (!str_contains($version, 'MariaDB')) {
            self::markTestSkipped('MySQL has no system versioned tables.');
        }
        $site = $this->makeSite('generic', 'wp_');
        $this->admin->exec('CREATE TABLE wp_log (id INT NOT NULL PRIMARY KEY, body TEXT NOT NULL) ENGINE=InnoDB WITH SYSTEM VERSIONING');
        $this->insert('wp_log', [1, 'http://live.example/x']);

        $this->adapt('generic', $site, null);

        self::assertStringContainsString('stage.example', $this->contents('wp_log'));
        self::assertStringNotContainsString('live.example', $this->contents('wp_log'));
    }

    /** `JSON` is a type of its own on MySQL and `longtext` on MariaDB; a generated column cannot be written and follows by itself. */
    public function testTheDomainIsReplacedInJsonColumnsAndGeneratedColumnsAreLeftToTheServer(): void
    {
        $site = $this->makeSite('generic', 'wp_');
        $this->admin->exec("CREATE TABLE wp_meta (id INT NOT NULL PRIMARY KEY, doc JSON NOT NULL, url VARCHAR(255) NOT NULL, copy VARCHAR(255) AS (CONCAT(url, 'copy')) STORED) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->admin->prepare('INSERT INTO wp_meta (id, doc, url) VALUES (1, ?, ?)')->execute(['{"u": "https://live.example/a", "n": [1, "http://live.example/b"]}', 'https://live.example/c']);

        $report = $this->adapt('generic', $site, null);

        $row = $this->admin->query('SELECT doc, url, copy FROM wp_meta')?->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertEquals(['u' => 'https://stage.example/a', 'n' => [1, 'http://stage.example/b']], json_decode((string) $row['doc'], true));
        self::assertSame('https://stage.example/ccopy', $row['copy']);
        self::assertStringContainsString('wp_meta.doc', $report);
    }

    public function testReplacingTheDomainLeavesTheTimeOfTheRowAsItWas(): void
    {
        $site = $this->makeSite('generic', 'wp_');
        $this->admin->exec('CREATE TABLE wp_times (id INT NOT NULL PRIMARY KEY, url VARCHAR(255) NOT NULL, ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP, dt DATETIME(3) NULL ON UPDATE CURRENT_TIMESTAMP(3)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->admin->exec("INSERT INTO wp_times VALUES (1, 'https://live.example/a', '2020-01-01 12:00:00', '2020-01-01 12:00:00.500')");

        $this->adapt('generic', $site, null);

        self::assertSame(['https://stage.example/a', '2020-01-01 12:00:00', '2020-01-01 12:00:00.500'], $this->admin->query('SELECT url, ts, dt FROM wp_times')?->fetch(PDO::FETCH_NUM));
    }

    // ------------------------------------------------------------------------------------------------------ the sites

    /** Makes the files and tables of a live site of this type and backs them up; returns the first part of the backup. */
    private function liveSite(string $type, string $prefix): string
    {
        $site = $this->makeSite($type, $prefix);
        $data = $this->base . '/data';
        $profiles = new ProfileStore($data . '/profiles');
        $profiles->save(SiteProfile::fromArray([
            'id' => 'live', 'type' => $type, 'path' => $site, 'storage' => $this->base . '/storage',
            'database' => $this->databaseSettings($prefix),
        ]));
        $executor = new Executor(new RunStore($data . '/runs'), new BackupRun($profiles, PluginRegistry::load(), $data), static fn (): Budget => Budget::unlimited());
        $run = $executor->execute($executor->start(['profile' => 'live'])->id);
        $name = BackupName::parse((string) ($run->state['result']['backup'] ?? ''));
        self::assertNotNull($name);

        return (new BackupCatalog(new LocalStorage($this->base . '/storage')))->archiveParts($name)[0];
    }

    private function makeSite(string $type, string $prefix): string
    {
        $site = $this->base . '/site';
        mkdir($site, 0777, true);
        match ($type) {
            'generic' => $this->genericSite($site, $prefix),
            'wordpress' => $this->wordPressSite($site, $prefix),
            'joomla' => $this->joomlaSite($site, $prefix),
            'prestashop9' => $this->prestaShopSite($site, $prefix),
            default => self::fail("Unknown type \"$type\"."),
        };

        return $site;
    }

    /**
     * Runs the steps of the type on the site, as a restore (with the imported tables) and `migrate` (without) do; returns the report
     * as JSON.
     *
     * @param list<string>|null $tables
     */
    private function adapt(string $type, string $site, ?array $tables): string
    {
        $websiteType = PluginRegistry::load()->get($type);
        $settings = ['root' => $site, 'database' => $this->databaseSettings('wp_'), 'from' => 'live.example', 'to' => 'stage.example', 'selfTest' => false];
        if ($type === 'prestashop9') {
            $settings['finalize'] = false;
        }
        $context = new Context($websiteType->requestBuilder()->build($settings, $tables), $journal = new FileJournal($this->base . '/journal'), new NullLogger(), false);
        $runner = new TickedRunner($websiteType->steps());
        $state = $runner->initialState();
        do {
            $outcome = $runner->tick($state, $context, Budget::unlimited());
            $state = $outcome->state;
        } while (!$outcome->finished);
        $journal->close();
        self::assertNull($state['failure'], (string) json_encode($state['failure']));

        return (string) json_encode($runner->report($state)->toArray(), JSON_UNESCAPED_SLASHES);
    }

    private function restore(string $archive, string $prefix): RunStatus
    {
        $settings = ['database' => $this->databaseSettings($prefix), 'from' => 'live.example', 'to' => 'stage.example', 'selfTest' => false];
        if (is_file($this->base . '/site/src/Core/Version.php')) {
            $settings['finalize'] = false; // it would start PrestaShop's console, which is not there
        }
        $executor = new Executor(new RunStore($this->base . '/restore-runs'), new RestoreRun(PluginRegistry::load()), static fn (): Budget => Budget::unlimited());
        $run = $executor->start(['archive' => $archive, 'root' => $this->base . '/copy', 'work' => $this->base . '/work', 'settings' => $settings]);

        return $executor->execute($run->id)->status;
    }

    private function genericSite(string $site, string $prefix): void
    {
        $this->write($site, 'index.php', '<?php echo 1;');
        $this->table("{$prefix}pages", 'id INT NOT NULL PRIMARY KEY, url VARCHAR(255) NOT NULL, body TEXT NOT NULL');
        $this->insert("{$prefix}pages", [1, 'http://live.example/', '<a href="http://live.example/a">a</a>']);
    }

    private function wordPressSite(string $site, string $prefix): void
    {
        $this->write($site, 'index.php', '<?php // WordPress');
        $this->write($site, 'wp-load.php', '<?php');
        $this->write($site, 'wp-settings.php', '<?php');
        $this->write($site, 'wp-admin/index.php', '<?php');
        $this->write($site, 'wp-includes/version.php', (string) file_get_contents(__DIR__ . '/../fixtures/wordpress/version-6.9.4.php'));
        $this->write($site, 'wp-config.php', "<?php\ndefine( 'DB_NAME', '{$this->database}' );\ndefine( 'DB_USER', 'root' );\n"
            . "define( 'DB_PASSWORD', '" . self::password() . "' );\ndefine( 'DB_HOST', 'db' );\n\$table_prefix = '$prefix';\n"
            . "if ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\nrequire_once ABSPATH . 'wp-settings.php';\n");

        $this->table("{$prefix}options", "option_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes'");
        foreach (['siteurl' => 'http://live.example', 'home' => 'http://live.example', "{$prefix}user_roles" => 'a:0:{}'] as $name => $value) {
            $this->admin->prepare("INSERT INTO `{$prefix}options` (option_name, option_value) VALUES (?, ?)")->execute([$name, $value]);
        }
        $this->table("{$prefix}usermeta", 'umeta_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, meta_key VARCHAR(255) NULL, meta_value LONGTEXT NULL');
        $this->table("{$prefix}users", "ID INT NOT NULL PRIMARY KEY, user_login VARCHAR(60) NOT NULL, user_url VARCHAR(100) NOT NULL DEFAULT ''");
        $this->insert("{$prefix}users", [1, 'admin', 'http://live.example']);
        $this->table("{$prefix}posts", 'ID INT NOT NULL PRIMARY KEY, post_content LONGTEXT NOT NULL, guid VARCHAR(255) NOT NULL');
        $this->insert("{$prefix}posts", [1, '<a href="http://live.example/p">p</a>', 'urn:post:1']);
        $this->table("{$prefix}postmeta", 'meta_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id INT NOT NULL, meta_key VARCHAR(255) NULL, meta_value LONGTEXT NULL');
    }

    private function joomlaSite(string $site, string $prefix): void
    {
        JoomlaSite::build($site);
        $config = (string) file_get_contents($site . '/configuration.php');
        file_put_contents($site . '/configuration.php', str_replace("\$dbprefix = 'joom_';", "\$dbprefix = '$prefix';", $config));
        $this->table("{$prefix}extensions", 'extension_id INT NOT NULL PRIMARY KEY, name VARCHAR(100) NOT NULL, element VARCHAR(100) NOT NULL, params TEXT NOT NULL');
        $this->insert("{$prefix}extensions", [1, 'files_joomla', 'joomla', '{}']);
        $this->table("{$prefix}content", 'id INT NOT NULL PRIMARY KEY, introtext TEXT NOT NULL');
        $this->insert("{$prefix}content", [1, '<a href="http://live.example/a">a</a>']);
    }

    private function prestaShopSite(string $site, string $prefix): void
    {
        $this->write($site, 'index.php', '<?php // PrestaShop');
        $this->write($site, 'src/Core/Version.php', "<?php\nfinal class Version\n{\n    public const VERSION = '9.0.2';\n}\n");
        $this->write($site, 'app/config/parameters.php', '<?php return ' . var_export(['parameters' => [
            'database_host' => 'db', 'database_port' => '3306', 'database_name' => $this->database, 'database_user' => 'root',
            'database_password' => self::password(), 'database_prefix' => $prefix, 'secret' => 'FAKE-SECRET',
        ]], true) . ';');
        $this->write($site, 'admin-x/themes/new-theme/.keep', '');

        $this->table("{$prefix}configuration", 'id_configuration INT NOT NULL AUTO_INCREMENT PRIMARY KEY, id_shop_group INT NULL, id_shop INT NULL, name VARCHAR(254) NOT NULL, value MEDIUMTEXT NULL, date_add DATETIME NOT NULL, date_upd DATETIME NOT NULL');
        foreach (['PS_SHOP_DOMAIN' => 'live.example', 'PS_SHOP_DOMAIN_SSL' => 'live.example', 'PS_SSL_ENABLED' => '0'] as $name => $value) {
            $this->admin->prepare("INSERT INTO `{$prefix}configuration` (name, value, date_add, date_upd) VALUES (?, ?, NOW(), NOW())")->execute([$name, $value]);
        }
        $this->table("{$prefix}shop_url", 'id_shop_url INT NOT NULL AUTO_INCREMENT PRIMARY KEY, id_shop INT NOT NULL, domain VARCHAR(255) NOT NULL, domain_ssl VARCHAR(255) NOT NULL, physical_uri VARCHAR(64) NOT NULL, virtual_uri VARCHAR(64) NOT NULL, main TINYINT(1) NOT NULL, active TINYINT(1) NOT NULL');
        $this->admin->exec("INSERT INTO `{$prefix}shop_url` (id_shop, domain, domain_ssl, physical_uri, virtual_uri, main, active) VALUES (1, 'live.example', 'live.example', '/', '', 1, 1)");
        $this->table("{$prefix}cms_lang", 'id_cms INT NOT NULL PRIMARY KEY, content LONGTEXT NULL');
        $this->insert("{$prefix}cms_lang", [1, '<a href="http://live.example/a">a</a>']);
    }

    // ------------------------------------------------------------------------------------------------------ helpers

    private function write(string $root, string $relative, string $content): void
    {
        if (!is_dir(dirname("$root/$relative"))) {
            mkdir(dirname("$root/$relative"), 0777, true);
        }
        file_put_contents("$root/$relative", $content);
    }

    private function table(string $name, string $columns): void
    {
        $this->admin->exec("CREATE TABLE `$name` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    /** @param list<int|string> $values */
    private function insert(string $table, array $values): void
    {
        $this->admin->prepare("INSERT INTO `$table` VALUES (" . implode(', ', array_fill(0, count($values), '?')) . ')')->execute($values);
    }

    /** @return list<string> the names of the tables that begin with the prefix, but not with the other one */
    private function tables(string $prefix, ?string $without = null): array
    {
        $statement = $this->admin->query('SHOW TABLES');
        self::assertNotFalse($statement);

        return array_values(array_filter(
            array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN)),
            static fn (string $name): bool => str_starts_with($name, $prefix) && ($without === null || !str_starts_with($name, $without)),
        ));
    }

    /** @return array<string, string> table => CHECKSUM TABLE */
    private function checksums(string $prefix): array
    {
        $checksums = [];
        foreach ($this->tables($prefix) as $table) {
            $statement = $this->admin->query("CHECKSUM TABLE `$table`");
            self::assertNotFalse($statement);
            $row = $statement->fetch(PDO::FETCH_NUM);
            $checksums[$table] = is_array($row) ? (string) $row[1] : '';
        }

        return $checksums;
    }

    /** Every value of every table of the prefix, one after the other. */
    private function contents(string $prefix, ?string $without = null): string
    {
        $contents = '';
        foreach ($this->tables($prefix, $without) as $table) {
            $statement = $this->admin->query("SELECT * FROM `$table`");
            self::assertNotFalse($statement);
            foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
                $contents .= implode("\n", array_map(strval(...), $row)) . "\n";
            }
        }

        return $contents;
    }

    /** @return array<string, mixed> */
    private function databaseSettings(string $prefix): array
    {
        return ['host' => 'db', 'port' => 3306, 'name' => $this->database, 'user' => 'root', 'password' => self::password(), 'prefix' => $prefix, 'driver' => 'pdo'];
    }

    private static function password(): string
    {
        $password = getenv('DB_ROOT_PASSWORD');

        return $password === false || $password === '' ? 'prestashop' : $password;
    }
}
