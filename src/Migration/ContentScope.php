<?php

declare(strict_types=1);

namespace ThreadSafe\Migration;

use ThreadSafe\Database\Connection;
use ThreadSafe\Database\TableInfo;

/**
 * Which tables of a database the content replacement may rewrite. A database can hold more than the site that is adapted - a
 * live site next to its restored copy, another application - so the replacement never runs over everything that is in it:
 * after a restore it rewrites the tables that were imported ({@see MigrationRequest::$tables}), in a migration those whose
 * name begins with the prefix of the site, and it only reports the others.
 */
final class ContentScope
{
    /**
     * @param array<string, TableInfo> $tables all tables of the database
     *
     * @return array{array<string, TableInfo>, array<string, TableInfo>} the tables to rewrite, and those to look at and report
     *                                                                  (none after a restore: what it did not import is not its business)
     */
    public static function split(MigrationRequest $request, Connection $db, array $tables): array
    {
        $key = $db->tableNameKey();

        if ($request->tables !== null) {
            $imported = array_flip(array_map($key, $request->tables));

            return [array_filter($tables, static fn (TableInfo $table): bool => isset($imported[$key($table->name)])), []];
        }

        $prefix = $key($db->settings->prefix);
        $own = array_filter($tables, static fn (TableInfo $table): bool => $prefix === '' || str_starts_with($key($table->name), $prefix));

        return [$own, array_diff_key($tables, $own)];
    }

    private function __construct()
    {
    }
}
