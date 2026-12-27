<?php

declare(strict_types=1);

namespace ThreadSafe\Database;

/**
 * Reads the structure of the current database (all base tables, their text columns and primary keys) with three
 * queries, so that inspecting hundreds of tables stays fast.
 */
final class SchemaInspector
{
    /** The `TABLE_TYPE`s of what holds rows of its own, as a list for SQL: MariaDB lists a system versioned table under a type of its own. */
    public const string TABLE_TYPES = "'BASE TABLE', 'SYSTEM VERSIONED'";

    /** `json` is a type of its own on MySQL (on MariaDB it is `longtext`). */
    private const array TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'];

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Generated columns are not among the text columns: nothing can be written to them, the server makes them from the others.
     *
     * @return array<string, TableInfo> keyed by table name, in name order
     */
    public function tables(): array
    {
        $tables = [];
        foreach ($this->db->select(
            "SELECT TABLE_NAME AS t, IFNULL(TABLE_ROWS, 0) AS r FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE IN (" . self::TABLE_TYPES . ") ORDER BY TABLE_NAME",
        ) as $row) {
            $tables[(string) $row['t']] = ['rows' => (int) $row['r'], 'text' => [], 'pk' => [], 'limits' => [], 'onUpdate' => []];
        }

        $marks = implode(',', array_fill(0, count(self::TEXT_TYPES), '?'));
        foreach ($this->db->select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d, CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ($marks)
               AND EXTRA NOT LIKE '%VIRTUAL GENERATED%' AND EXTRA NOT LIKE '%STORED GENERATED%' ORDER BY TABLE_NAME, ORDINAL_POSITION",
            self::TEXT_TYPES,
        ) as $row) {
            if (isset($tables[(string) $row['t']])) {
                $tables[(string) $row['t']]['text'][] = (string) $row['c'];
                if ($row['n'] !== null) {
                    // char and varchar are counted in characters; for the text types the figure is in bytes
                    $tables[(string) $row['t']]['limits'][(string) $row['c']] = [in_array((string) $row['d'], ['char', 'varchar'], true) ? 'chars' : 'bytes', (int) $row['n']];
                }
            }
        }

        foreach ($this->db->select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND LOWER(EXTRA) LIKE '%on update%' ORDER BY TABLE_NAME, ORDINAL_POSITION",
        ) as $row) {
            if (isset($tables[(string) $row['t']])) {
                $tables[(string) $row['t']]['onUpdate'][] = (string) $row['c'];
            }
        }

        foreach ($this->db->select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY TABLE_NAME, ORDINAL_POSITION",
        ) as $row) {
            if (isset($tables[(string) $row['t']])) {
                $tables[(string) $row['t']]['pk'][] = (string) $row['c'];
            }
        }

        $result = [];
        foreach ($tables as $name => $info) {
            $result[$name] = new TableInfo($name, $info['text'], $info['pk'], $info['rows'], $info['limits'], $info['onUpdate']);
        }

        return $result;
    }
}
