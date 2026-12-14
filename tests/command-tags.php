<?php

declare(strict_types=1);

namespace Lab;

use PgSql\Connection;
use PgSql\Result;

require __DIR__ . '/Store.php';

function oneResult(Connection $db, string $sql): Result
{
    same(true, pg_send_query($db, $sql));
    $result = pg_get_result($db);
    same(false, pg_get_result($db));
    return $result;
}

$socket = $argv[1] ?? '';
checkSocket($socket);
$writer = pg_connect("host=$socket port=55432 dbname=postgres user=phpdb_fixture", PGSQL_CONNECT_FORCE_NEW);
$reader = pg_connect("host=$socket port=55432 dbname=postgres user=phpdb_fixture", PGSQL_CONNECT_FORCE_NEW);
pg_query($writer, 'CREATE TABLE command_probe (id INTEGER PRIMARY KEY)');
pg_query($writer, 'INSERT INTO command_probe VALUES (1)');

foreach ([
    [2, 'normal', 'COMMIT', '1,2'],
    [3, 'caught', 'ROLLBACK', '1,2'],
    [4, 'savepoint', 'COMMIT', '1,2,4'],
] as [$id, $case, $expectedTag, $ids]) {
    pg_query($writer, 'BEGIN');
    pg_query_params($writer, 'INSERT INTO command_probe VALUES ($1)', [$id]);
    if ($case === 'savepoint') {
        pg_query($writer, 'SAVEPOINT duplicate');
    }
    if ($case !== 'normal') {
        $error = oneResult($writer, 'INSERT INTO command_probe VALUES (1)');
        same('23505', pg_result_error_field($error, PGSQL_DIAG_SQLSTATE));
        same(PGSQL_TRANSACTION_INERROR, pg_transaction_status($writer));
    }
    if ($case === 'savepoint') {
        pg_query($writer, 'ROLLBACK TO SAVEPOINT duplicate');
        pg_query($writer, 'RELEASE SAVEPOINT duplicate');
    }
    $reply = oneResult($writer, 'COMMIT');
    same(PGSQL_COMMAND_OK, pg_result_status($reply));
    $tag = pg_result_status($reply, PGSQL_STATUS_STRING);
    same($expectedTag, $tag);
    $visible = pg_fetch_result(pg_query($reader, "SELECT string_agg(id::text, ',' ORDER BY id) FROM command_probe"), 0, 0);
    same($ids, $visible);
    printf("PASS  PostgreSQL  %-10s  PGSQL_COMMAND_OK  %-8s  reader=%s\n", $case, $tag, $visible);
}
