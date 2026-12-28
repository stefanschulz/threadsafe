<?php

declare(strict_types=1);

namespace ThreadSafe\Database;

/**
 * The head of a `CREATE TRIGGER` statement. MariaDB returns a trigger as it was written, so a name or a table that was written with the
 * database before it (`shop.t`) keeps it, and importing such a statement makes the trigger in that database instead of the one of the
 * restore. A trigger and its table always share a database, so the database can be left out without knowing which one it is. The body is
 * the site's own code and stays as it is.
 */
final class TriggerStatement
{
    /** White space and comments (of an executable comment only the marks, its content counts), then quoted text, a word or one other byte. */
    private const string TOKEN = '~(?<skip>\s+|--(?=\s|\z)[^\n]*|#[^\n]*|/\*M?!\d*|\*/|/\*.*?\*/)|`(?:[^`]|``)*`|"(?:[^"\\\\]|\\\\.|"")*"|\'(?:[^\'\\\\]|\\\\.|\'\')*\'|[0-9A-Za-z_$\x80-\xff]+|.~As';

    /** The statement without the database before the name of the trigger and before the name of its table; any other statement unchanged. */
    public static function unqualified(string $sql): string
    {
        $cuts = [];
        $next = 'TRIGGER'; // what is looked for: TRIGGER, then the name, then ON, then the table
        $name = null; // where the identifier begins that may turn out to be the database
        $offset = 0;
        while (preg_match(self::TOKEN, $sql, $m, 0, $offset) === 1) {
            $at = $offset;
            $offset += strlen($m[0]);
            if (($m['skip'] ?? '') !== '') {
                continue;
            }
            $word = strtoupper($m[0]);
            if ($name !== null) {
                if ($word === '.') {
                    // cut up to the name itself, with the dot and what stands around it
                    while (preg_match(self::TOKEN, $sql, $after, 0, $offset) === 1 && ($after['skip'] ?? '') !== '') {
                        $offset += strlen($after[0]);
                    }
                    $cuts[] = [$name, $offset - $name];
                }
                $name = null;
                if ($next === 'done') {
                    break;
                }
                if ($word === '.') {
                    continue;
                }
            }
            if ($next === 'TRIGGER') {
                $next = $word === 'TRIGGER' ? 'name' : 'TRIGGER';
            } elseif ($next === 'name' || $next === 'table') {
                if ($next === 'name' && in_array($word, ['IF', 'NOT', 'EXISTS'], true)) {
                    continue;
                }
                $name = $at;
                $next = $next === 'name' ? 'ON' : 'done';
            } elseif ($next === 'ON' && $word === 'ON') {
                $next = 'table';
            }
        }
        foreach (array_reverse($cuts) as [$start, $length]) {
            $sql = substr_replace($sql, '', $start, $length);
        }

        return $sql;
    }
}
