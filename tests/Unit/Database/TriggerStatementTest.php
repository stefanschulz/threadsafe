<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadSafe\Database\TriggerStatement;

final class TriggerStatementTest extends TestCase
{
    /** @return iterable<string, array{string, string}> the statement as the server shows it, and as it is to be */
    public static function statements(): iterable
    {
        $definer = 'CREATE DEFINER=`root`@`%` ';
        $rest = ' FOR EACH ROW INSERT INTO shop.log VALUES (NEW.a)';

        yield 'name' => [$definer . 'TRIGGER shop.t1 BEFORE INSERT ON t' . $rest, $definer . 'TRIGGER t1 BEFORE INSERT ON t' . $rest];
        yield 'table' => [$definer . 'TRIGGER t2 BEFORE UPDATE ON shop.t' . $rest, $definer . 'TRIGGER t2 BEFORE UPDATE ON t' . $rest];
        yield 'quoted, spaces and comments' => [
            $definer . 'trigger /* c */ `shop` . `t3` after insert on /* d */ `sh``op`.`t` for each row set @a = 1',
            $definer . 'trigger /* c */ `t3` after insert on /* d */ `t` for each row set @a = 1',
        ];
        yield 'if not exists, ansi quotes' => [
            $definer . 'TRIGGER IF NOT EXISTS "shop"."t4" AFTER DELETE ON "shop"."t"' . $rest,
            $definer . 'TRIGGER IF NOT EXISTS "t4" AFTER DELETE ON "t"' . $rest,
        ];
        yield 'executable comments and line comments' => [
            "CREATE /*!50017 DEFINER=`trigger`@`on.host`*/ /*!50003 TRIGGER -- shop.x\nshop.t5 BEFORE INSERT ON # on a.b\n shop.t" . $rest . ' */',
            "CREATE /*!50017 DEFINER=`trigger`@`on.host`*/ /*!50003 TRIGGER -- shop.x\nt5 BEFORE INSERT ON # on a.b\n t" . $rest . ' */',
        ];
        yield 'nothing to leave out' => [$definer . 'TRIGGER `a.b` BEFORE INSERT ON `on`' . $rest, $definer . 'TRIGGER `a.b` BEFORE INSERT ON `on`' . $rest];
        yield 'not a trigger' => ['SET sql_mode = \'\'', 'SET sql_mode = \'\''];
    }

    #[DataProvider('statements')]
    public function testTheDatabaseIsLeftOutOfTheHeadOnly(string $sql, string $expected): void
    {
        self::assertSame($expected, TriggerStatement::unqualified($sql));
    }
}
