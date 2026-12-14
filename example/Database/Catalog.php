<?php

declare(strict_types=1);

namespace DatabaseExample;

use Obscuretone\Database\Column;
use Obscuretone\Database\ConnectionInterface;
use Obscuretone\Database\SchemaInspectorInterface;

/** Base tables in SQLite main or the current PostgreSQL schema. */
final readonly class Catalog implements SchemaInspectorInterface
{
    public function __construct(private ConnectionInterface $db)
    {
    }

    public function tables(): array
    {
        $sql = match ($this->db->dialect()) {
            'sqlite' => "SELECT name FROM main.sqlite_schema
                         WHERE type = 'table' AND name NOT GLOB 'sqlite_*' ORDER BY name",
            'postgresql' => "SELECT tablename AS name FROM pg_catalog.pg_tables
                             WHERE schemaname = current_schema() ORDER BY tablename",
            'mysql' => "SELECT TABLE_NAME AS name FROM information_schema.TABLES
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
        };
        $names = [];
        foreach ($this->db->query($sql) as $row) {
            $names[] = $row['name'];
        }
        return $names;
    }

    public function columns(string $table): array
    {
        if (!in_array($table, $this->tables(), true)) {
            return [];
        }
        $sqlite = $this->db->dialect() === 'sqlite';
        $sql = match ($this->db->dialect()) {
            'mysql' => <<<'SQL'
            SELECT c.COLUMN_NAME AS column_name, c.COLUMN_TYPE AS native_type,
                   CASE WHEN c.IS_NULLABLE = 'NO' THEN 1 ELSE 0 END AS required,
                   k.ORDINAL_POSITION AS key_position
            FROM information_schema.COLUMNS c
            LEFT JOIN information_schema.KEY_COLUMN_USAGE k ON k.TABLE_SCHEMA = c.TABLE_SCHEMA
                AND k.TABLE_NAME = c.TABLE_NAME AND k.COLUMN_NAME = c.COLUMN_NAME
                AND k.CONSTRAINT_NAME = 'PRIMARY'
            WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = ? ORDER BY c.ORDINAL_POSITION
            SQL,
            'sqlite' => <<<'SQL'
            SELECT name AS column_name, type AS native_type, "notnull" AS required, pk AS key_position
            FROM pragma_table_xinfo(?, 'main') WHERE hidden <> 1 ORDER BY cid
            SQL,
            'postgresql' => <<<'SQL'
            SELECT a.attname AS column_name, format_type(a.atttypid, a.atttypmod) AS native_type,
                   CASE WHEN a.attnotnull THEN 1 ELSE 0 END AS required,
                   (SELECT k.ord FROM pg_catalog.pg_index i,
                       unnest(i.indkey) WITH ORDINALITY AS k(num, ord)
                    WHERE i.indrelid = c.oid AND i.indisprimary AND k.num = a.attnum
                      AND k.ord <= i.indnkeyatts) AS key_position
            FROM pg_catalog.pg_attribute a
            JOIN pg_catalog.pg_class c ON a.attrelid = c.oid
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = current_schema() AND c.relname = ? AND a.attnum > 0 AND NOT a.attisdropped
            ORDER BY a.attnum
            SQL,
        };
        $columns = [];
        foreach ($this->db->query($sql, [$table]) as $row) {
            $position = (int) $row['key_position'] ?: null;
            $nullable = !(bool) $row['required'];
            // SQLite's declared PK and effective nullability can differ.
            if ($sqlite && $position !== null && $nullable) {
                $nullable = null;
            }
            $columns[] = new Column($row['column_name'], $row['native_type'], $nullable, $position);
        }
        return $columns;
    }
}
