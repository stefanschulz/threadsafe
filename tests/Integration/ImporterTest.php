<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ThreadSafe\Backup\Dumper;
use ThreadSafe\Database\Connection;
use ThreadSafe\Database\DatabaseSettings;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Restore\ImportException;
use ThreadSafe\Restore\Importer;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Tests\Support\TortureDatabase;

/**
 * The importer against a real server: dumps of the Dumper go into an empty database through the plain PHP statement loop
 * (no `mysql` client), in one tick and tick by tick, with both PHP interfaces, with another table prefix, after a crash in
 * the middle of a file, and with a broken dump.
 */
final class ImporterTest extends IntegrationTestCase
{
    use TempDirectory;

    private PDO $admin;

    private string $source = '';

    private string $copy = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = new PDO('mysql:host=db;charset=utf8mb4', 'root', self::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $suffix = bin2hex(random_bytes(4));
        $this->source = "threadsafe_imp_src_$suffix";
        $this->copy = "threadsafe_imp_copy_$suffix";
    }

    protected function tearDown(): void
    {
        if ($this->source !== '') {
            $this->admin->exec("DROP DATABASE IF EXISTS `{$this->source}`");
        }
        $this->admin->exec("DROP DATABASE IF EXISTS `{$this->copy}`");
        $this->cleanUpTempDirectories();
    }

    /** @return iterable<string, array{string, bool}> driver, whether the whole import runs in one tick */
    public static function runs(): iterable
    {
        yield 'pdo, one tick' => ['pdo', true];
        yield 'mysqli, one tick' => ['mysqli', true];
        yield 'pdo, a tick per statement' => ['pdo', false];
        yield 'mysqli, a tick per statement' => ['mysqli', false];
    }

    #[DataProvider('runs')]
    public function testADumpComesBackAsTheSameDatabase(string $driver, bool $oneTick): void
    {
        TortureDatabase::create($this->admin, $this->source);
        $directory = $this->dump($this->source, ['structureOnly' => ['log'], 'statementBytes' => 3000, 'bigCellBytes' => 1000, 'pieceBytes' => 700, 'maxPacket' => 8000]);
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $state = $this->import($directory, $driver, $oneTick, []);

        if ($oneTick) {
            self::assertSame(1, $state['ticks']);
        } else {
            self::assertGreaterThan(50, $state['ticks'], 'a tick per statement');
        }
        self::assertSame(0, $state['restarts']);
        self::assertSame($state['total'], $state['bytes']);
        self::assertStringEqualsFile($directory . '/' . Importer::MARKER, "{$state['file']} 0 ;", 'it holds the position reached, for a tick whose state is lost');

        foreach (['binkey', 'blobs', 'docs', 'items', 'nopk', 'types'] as $table) {
            self::assertSame($this->checksum($this->source, $table), $this->checksum($this->copy, $table), "CHECKSUM TABLE $table");
        }
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM `{$this->copy}`.log"), 'a structure-only table has no rows');
        self::assertSame(
            $this->value("SELECT GROUP_CONCAT(a ORDER BY a) FROM `{$this->source}`.a_dependent_view"),
            $this->value("SELECT GROUP_CONCAT(a ORDER BY a) FROM `{$this->copy}`.a_dependent_view"),
            'the view that uses another view',
        );
        $this->admin->exec("USE `{$this->copy}`");
        $this->admin->exec("INSERT INTO log (n, note) VALUES (1, 'x')");
        self::assertSame('[x]', $this->value('SELECT note FROM log'), 'the trigger exists and was not fired by the import');
    }

    public function testTheShopOfTheTestStackComesBackWithAnotherPrefix(): void
    {
        $this->source = '';   // the source is only read
        $directory = $this->dump('prestashop', ['structureOnly' => ['log', 'connections', 'connections_source', 'connections_page', 'guest', 'pagenotfound', 'page_viewed']], 'ps_');
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $state = $this->import($directory, 'pdo', true, ['prefixFrom' => 'ps_', 'prefixTo' => 'xy_']);

        self::assertSame('xy_', $state['prefixTo']);
        $tables = $this->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$this->copy}' ORDER BY 1");
        self::assertGreaterThan(250, count($tables));
        self::assertSame([], array_values(array_filter($tables, static fn (mixed $t): bool => !str_starts_with((string) $t, 'xy_'))), 'every table has the new prefix');
        $different = [];
        foreach ($tables as $table) {
            $original = 'ps_' . substr((string) $table, 3);
            if (in_array($original, ['ps_log', 'ps_connections', 'ps_connections_source', 'ps_connections_page', 'ps_guest', 'ps_pagenotfound', 'ps_page_viewed'], true)) {
                continue;
            }
            if ($this->checksum('prestashop', $original) !== $this->checksum($this->copy, (string) $table)) {
                $different[] = $table;
            }
        }
        self::assertSame([], $different, 'every table has the rows of the original');
    }

    public function testViewsAndTriggersStopAPrefixChangeBeforeAnythingHappens(): void
    {
        TortureDatabase::create($this->admin, $this->source);
        $directory = $this->dump($this->source, []);
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        try {
            (new Importer($this->open($this->copy, 'pdo')))->initialState(['directory' => $directory, 'prefixFrom' => '', 'prefixTo' => 'xy_']);
            self::fail('The prefix change should have been refused.');
        } catch (ImportException $e) {
            self::assertStringContainsString('views or triggers', $e->getMessage());
        }
        self::assertSame([], $this->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$this->copy}'"));
    }

    public function testForeignKeysStopAPrefixChange(): void
    {
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/0001_a.sql', "DROP TABLE IF EXISTS `a`;\nCREATE TABLE `a` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB;\n");
        file_put_contents($directory . '/0002_b.sql', "DROP TABLE IF EXISTS `b`;\nCREATE TABLE `b` (`id` int NOT NULL, CONSTRAINT `fk` FOREIGN KEY (`id`) REFERENCES `a` (`id`)) ENGINE=InnoDB;\n");
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('foreign keys');
        (new Importer($this->open($this->copy, 'pdo')))->initialState(['directory' => $directory, 'prefixFrom' => '', 'prefixTo' => 'xy_']);
    }

    public function testACrashInTheMiddleOfAFileRestartsThatFile(): void
    {
        TortureDatabase::create($this->admin, $this->source);
        $directory = $this->dump($this->source, ['statementBytes' => 1500]);
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $importer = new Importer($this->open($this->copy, 'pdo'));
        $state = $importer->initialState(['directory' => $directory]);
        $items = array_search('0004_items.sql', $state['files'], true);
        self::assertIsInt($items);
        while ($state['file'] < $items || $state['offset'] === 0) {
            $state = (new Importer($this->open($this->copy, 'pdo')))->tick($state, new Budget(0.0))->state;
        }
        self::assertSame($items, $state['file']);
        self::assertGreaterThan(0, $state['offset']);

        // a process that ran one more statement and died before it saved its state: the work is in the database, the state is
        // the old one, and the marker file of the tick is still there
        $lost = (new Importer($this->open($this->copy, 'pdo')))->tick($state, new Budget(0.0));
        self::assertGreaterThan($state['offset'], $lost->state['offset']);
        file_put_contents($directory . '/' . Importer::MARKER, (string) $items);

        $finished = $this->resume($state);

        self::assertSame(1, $finished['restarts']);
        foreach (['binkey', 'blobs', 'docs', 'items', 'nopk', 'types'] as $table) {
            self::assertSame($this->checksum($this->source, $table), $this->checksum($this->copy, $table), "CHECKSUM TABLE $table");
        }
    }

    /** The run state was not saved after a tick (a full disk, a process that died): the work is in the database, the state is the old one. */
    public function testATickWhoseStateIsLostDoesNotRunItsStatementsTwice(): void
    {
        $this->admin->exec("CREATE DATABASE `{$this->source}` CHARACTER SET utf8mb4");
        $this->admin->exec("CREATE TABLE `{$this->source}`.plain (n int NOT NULL, body longtext) ENGINE=InnoDB");
        // a cell can only be written in pieces where a key finds the row again
        $this->admin->exec("CREATE TABLE `{$this->source}`.pieces (n int NOT NULL PRIMARY KEY, body longtext) ENGINE=InnoDB");
        for ($n = 1; $n <= 12; ++$n) {
            $this->admin->exec("INSERT INTO `{$this->source}`.plain VALUES ($n, REPEAT('x', 200))");
        }
        $this->admin->exec("INSERT INTO `{$this->source}`.pieces VALUES (1, REPEAT('y', 3000))");
        $directory = $this->dump($this->source, ['statementBytes' => 600, 'bigCellBytes' => 1000, 'pieceBytes' => 500, 'maxPacket' => 8000]);
        self::assertStringContainsString('CONCAT', (string) file_get_contents($directory . '/0001_pieces.sql'), 'the cell is written in pieces');

        $lose = 0;
        do {
            ++$lose;
            $this->admin->exec("DROP DATABASE IF EXISTS `{$this->copy}`");
            $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");
            $state = (new Importer($this->open($this->copy, 'pdo')))->initialState(['directory' => $directory]);
            $ticks = 0;
            do {
                $outcome = (new Importer($this->open($this->copy, 'pdo')))->tick($state, new Budget(0.0));
                // the result of this one tick is never saved
                if (++$ticks === $lose) {
                    $outcome = (new Importer($this->open($this->copy, 'pdo')))->tick($state, new Budget(0.0));
                }
                $state = $outcome->state;
                self::assertLessThan(500, $ticks, 'the import ends');
            } while (!$outcome->finished);

            foreach (['plain', 'pieces'] as $table) {
                self::assertSame($this->checksum($this->source, $table), $this->checksum($this->copy, $table), "CHECKSUM TABLE $table after losing tick $lose");
            }
        } while ($lose < $ticks);

        self::assertGreaterThan(15, $lose, 'a tick per statement');
    }

    /** The first and the last table of the import, by which it knows that its tables are still there, are versioned ones. */
    public function testSystemVersionedTablesAreNotTakenForAnEmptiedDatabase(): void
    {
        if (!str_contains((string) $this->value('SELECT VERSION()'), 'MariaDB')) {
            self::markTestSkipped('MySQL has no system versioned tables.');
        }
        $this->admin->exec("CREATE DATABASE `{$this->source}` CHARACTER SET utf8mb4");
        foreach (['a_log' => ' WITH SYSTEM VERSIONING', 'middle' => '', 'z_log' => ' WITH SYSTEM VERSIONING'] as $table => $versioning) {
            $this->admin->exec("CREATE TABLE `{$this->source}`.`$table` (n int NOT NULL PRIMARY KEY, body varchar(200)) ENGINE=InnoDB$versioning");
            for ($n = 1; $n <= 6; ++$n) {
                $this->admin->exec("INSERT INTO `{$this->source}`.`$table` VALUES ($n, REPEAT('x', 100))");
            }
        }
        $directory = $this->dump($this->source, ['statementBytes' => 300]);
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $state = (new Importer($this->open($this->copy, 'pdo')))->initialState(['directory' => $directory]);
        $ticks = 0;
        do {
            $outcome = (new Importer($this->open($this->copy, 'pdo')))->tick($state, new Budget(0.0));
            $state = $outcome->state;
            self::assertSame(0, $state['restarts'], "after tick $ticks");
            self::assertLessThan(200, ++$ticks, 'the import ends');
        } while (!$outcome->finished);

        foreach (['a_log', 'middle', 'z_log'] as $table) {
            self::assertSame($this->value("SELECT COUNT(*) FROM `{$this->source}`.`$table`"), $this->value("SELECT COUNT(*) FROM `{$this->copy}`.`$table`"), $table);
        }
    }

    /** Tables that vanish again and again (something else empties the database) end the import with a message, not never. */
    public function testAnImportWhoseTablesKeepVanishingStops(): void
    {
        $directory = $this->tempDirectory();
        foreach (['0001_a.sql' => 'a', '0002_b.sql' => 'b'] as $file => $table) {
            file_put_contents("$directory/$file", "DROP TABLE IF EXISTS `$table`;\nCREATE TABLE `$table` (n int) ENGINE=InnoDB;\nINSERT INTO `$table` VALUES (1);\nINSERT INTO `$table` VALUES (2);\n");
        }
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");
        $state = (new Importer($this->open($this->copy, 'pdo')))->initialState(['directory' => $directory]);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('disappeared');
        for ($tick = 0; $tick < 200; ++$tick) {
            $state = (new Importer($this->open($this->copy, 'pdo')))->tick($state, new Budget(0.0))->state;
            if ($state['file'] === 1) {
                $this->admin->exec("DROP TABLE IF EXISTS `{$this->copy}`.`a`, `{$this->copy}`.`b`");
            }
        }
    }

    /** A tick may end between `SET sql_mode` and `CREATE TRIGGER`; the next one begins with the settings of the session again. */
    public function testEveryTriggerKeepsItsSqlModeWhenTheImportRunsInSteps(): void
    {
        $this->admin->exec("CREATE DATABASE `{$this->source}` CHARACTER SET utf8mb4");
        $this->admin->exec("CREATE TABLE `{$this->source}`.t (v varchar(20), w varchar(20)) ENGINE=InnoDB");
        $source = $this->open($this->source, 'pdo');
        $source->run("SET sql_mode = 'ANSI_QUOTES,PIPES_AS_CONCAT'");
        $source->run("CREATE TRIGGER a_concat BEFORE INSERT ON t FOR EACH ROW SET NEW.v = 'x' || 'y'");
        $source->run("SET sql_mode = 'NO_BACKSLASH_ESCAPES'");
        $source->run("CREATE TRIGGER b_backslash BEFORE INSERT ON t FOR EACH ROW FOLLOWS a_concat SET NEW.w = '\\n'");
        $directory = $this->dump($this->source, []);
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $this->import($directory, 'pdo', false, []);

        $modes = 'SELECT GROUP_CONCAT(SQL_MODE ORDER BY TRIGGER_NAME SEPARATOR \' / \') FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ';
        self::assertSame($this->value("$modes'{$this->source}'"), $this->value("$modes'{$this->copy}'"));
        $this->admin->exec("INSERT INTO `{$this->copy}`.t VALUES (NULL, NULL)");
        self::assertSame('xy', $this->value("SELECT v FROM `{$this->copy}`.t"));
        self::assertSame('\\n', $this->value("SELECT w FROM `{$this->copy}`.t"));
    }

    /** A backup names the modes of the server it comes from; MySQL 8 does not know every one of MariaDB. */
    public function testASqlModeThatTheServerDoesNotKnowIsLeftOutOfATrigger(): void
    {
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/0001_t.sql', "DROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`v` varchar(20)) ENGINE=InnoDB;\n");
        file_put_contents($directory . '/_triggers.sql', "SET sql_mode = 'PIPES_AS_CONCAT,NO_AUTO_CREATE_USER,NO_SUCH_MODE';\nDROP TRIGGER IF EXISTS `x`;\nDELIMITER ;;\nCREATE TRIGGER `x` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.v = 'x' || 'y' ;;\nDELIMITER ;\n");
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");

        $state = $this->import($directory, 'pdo', false, []);

        $this->admin->exec("INSERT INTO `{$this->copy}`.t VALUES (NULL)");
        self::assertSame('xy', $this->value("SELECT v FROM `{$this->copy}`.t"));
        self::assertCount(1, $state['warnings']);
        self::assertStringContainsString('NO_SUCH_MODE', $state['warnings'][0]);
        self::assertStringNotContainsString('NO_AUTO_CREATE_USER', $state['warnings'][0]);
    }

    /** A backup made before the dumper left the database name out: the trigger must still go to the database of the restore. */
    public function testATriggerNamedWithItsDatabaseStaysInTheRestoredOne(): void
    {
        $other = $this->copy . '_other';
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/0001_t.sql', "DROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`a` int NULL, `b` int NULL) ENGINE=InnoDB;\n");
        file_put_contents($directory . '/_triggers.sql', "DROP TRIGGER IF EXISTS `t_name`;\nDELIMITER ;;\nCREATE TRIGGER $other.t_name BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1\n;;\nDELIMITER ;\n"
            . "DROP TRIGGER IF EXISTS `t_table`;\nDELIMITER ;;\nCREATE DEFINER=CURRENT_USER TRIGGER t_table BEFORE UPDATE ON `$other`.`t` FOR EACH ROW SET NEW.b = 2\n;;\nDELIMITER ;\n");
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");
        $this->admin->exec("CREATE DATABASE `$other` CHARACTER SET utf8mb4");
        $this->admin->exec("CREATE TABLE `$other`.t (a int NULL, b int NULL) ENGINE=InnoDB");

        try {
            $this->import($directory, 'pdo', false, []);

            self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '$other'"));
            self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$this->copy}'"));
        } finally {
            $this->admin->exec("DROP DATABASE IF EXISTS `$other`");
        }
    }

    public function testAnErrorNamesTheFileAndThePositionButNotTheValues(): void
    {
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/0001_t.sql', "DROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB;\nINSERT INTO `t` (`id`) VALUES\n(7),\n(7);\n");
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");
        $importer = new Importer($this->open($this->copy, 'pdo'));

        try {
            $importer->tick($importer->initialState(['directory' => $directory]), Budget::unlimited());
            self::fail('The import should have failed.');
        } catch (ImportException $e) {
            self::assertStringContainsString('"0001_t.sql" failed at byte', $e->getMessage());
            self::assertStringContainsString('INSERT INTO `t`', $e->getMessage());
            self::assertStringNotContainsString('(7)', $e->getMessage());
        }
        self::assertFileExists($directory . '/' . Importer::MARKER, 'after an error the file starts again on resume');
    }

    public function testTheEmptyValueOfAnEnumThatDoesNotListItIsRestoredAsItWas(): void
    {
        // field test, a real PrestaShop 9: ps_product.redirect_type is an ENUM without the empty option, and 112 rows still hold the empty value
        // (index 0, the error value of an ENUM, which an upgrade left in the column). The dump has '' for them and the import must not stop on the
        // warning "Data truncated for column": the same state comes back.
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/0001_t.sql', "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nDROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`id` int NOT NULL, `redirect_type` enum('404','301-product','default') NOT NULL DEFAULT 'default', PRIMARY KEY (`id`)) ENGINE=InnoDB;\n"
            . "INSERT INTO `t` (`id`, `redirect_type`) VALUES\n(1,'404'),\n(2,''),\n(3,'default');\n");
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");
        $db = $this->open($this->copy, 'pdo');
        $importer = new Importer($db);

        $importer->tick($importer->initialState(['directory' => $directory]), Budget::unlimited());

        self::assertSame(3, (int) $db->scalar('SELECT COUNT(*) FROM `t`'));
        self::assertSame([['id' => 2, 'index' => 0, 'value' => '']], array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'index' => (int) $r['i'], 'value' => (string) $r['redirect_type']], $db->select('SELECT id, redirect_type, redirect_type + 0 AS i FROM `t` WHERE id = 2')), 'index 0, as in the source');
    }

    public function testAValueThatIsTooLongForItsColumnStillStopsTheImport(): void
    {
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/0001_t.sql', "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nDROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`id` int NOT NULL, `name` varchar(3) NOT NULL, `kind` enum('a','b') NOT NULL DEFAULT 'a', PRIMARY KEY (`id`)) ENGINE=InnoDB;\n"
            . "INSERT INTO `t` (`id`, `name`, `kind`) VALUES\n(1,'too long for it','a');\n");
        $this->admin->exec("CREATE DATABASE `{$this->copy}` CHARACTER SET utf8mb4");
        $importer = new Importer($this->open($this->copy, 'pdo'));

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('damaged data');

        $importer->tick($importer->initialState(['directory' => $directory]), Budget::unlimited());
    }

    public function testNoSqlFilesIsAnError(): void
    {
        $this->expectException(ImportException::class);
        (new Importer($this->open('prestashop', 'pdo')))->initialState(['directory' => $this->tempDirectory()]);
    }

    // ---------------------------------------------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $parameters
     */
    private function dump(string $database, array $parameters, string $prefix = ''): string
    {
        $directory = $this->tempDirectory();
        $dumper = new Dumper(Connection::open(new DatabaseSettings('db', 3306, $database, 'root', self::password(), $prefix, 'pdo')));
        $outcome = $dumper->tick($dumper->initialState([...$parameters, 'directory' => $directory, 'snapshot' => true]), Budget::unlimited());
        self::assertTrue($outcome->finished);

        return $directory;
    }

    /**
     * Runs the import to its end; every tick in a "new process": new connection and importer, the state through JSON.
     *
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed> the final state, plus `ticks`
     */
    private function import(string $directory, string $driver, bool $oneTick, array $parameters): array
    {
        $state = (new Importer($this->open($this->copy, $driver)))->initialState([...$parameters, 'directory' => $directory]);

        return $this->resume($state, $driver, $oneTick);
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function resume(array $state, string $driver = 'pdo', bool $oneTick = false): array
    {
        for ($tick = 1; $tick <= 20000; ++$tick) {
            $outcome = (new Importer($this->open($this->copy, $driver)))->tick(
                json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
                $oneTick ? Budget::unlimited() : new Budget(0.0),
            );
            $state = $outcome->state;
            if ($outcome->finished) {
                return [...$state, 'ticks' => $tick];
            }
        }

        self::fail('The import did not finish.');
    }

    private function open(string $database, string $driver): Connection
    {
        return Connection::open(new DatabaseSettings('db', 3306, $database, 'root', self::password(), '', $driver));
    }

    private function checksum(string $database, string $table): string
    {
        $statement = $this->admin->query("CHECKSUM TABLE `$database`.`$table`");
        self::assertNotFalse($statement);
        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) ? (string) $row[1] : '';
    }

    private function value(string $sql): mixed
    {
        $statement = $this->admin->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $statement = $this->admin->query($sql);
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function password(): string
    {
        $password = getenv('DB_ROOT_PASSWORD');

        return $password === false || $password === '' ? 'prestashop' : $password;
    }
}
