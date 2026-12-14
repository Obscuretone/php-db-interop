<?php

declare(strict_types=1);

namespace Lab;

use PDO;
use Publishing\RequestMismatch;
use Publishing\StaleRevision;
use RuntimeException;
use function Publishing\stageRename;

require __DIR__ . '/Store.php';
require __DIR__ . '/../example/Publishing.php';

$socket = $argv[1] ?? '';
checkSocket($socket);
$inputs = [
    'first commits' => ['42', 'published', 'replayed'],
    'first aborts' => ['42', 'published', 'applied'],
    'key reused for another edit' => ['42', 'changed', 'key conflict'],
    'two editors on one revision' => ['43', 'changed', 'revision conflict'],
];

if (($argv[2] ?? null) === 'writer') {
    $name = $argv[3] ?? '';
    $case = $argv[4] ?? '';
    if (!preg_match('/^lab_[a-f0-9]{12}$/D', $name) || !isset($inputs[$case])) {
        throw new RuntimeException('Expected a disposable test database and scenario.');
    }
    [$key, $slug] = $inputs[$case];
    $db = new PDO("pgsql:host=$socket;port=55432;dbname=$name;connect_timeout=5", 'phpdb_fixture');
    $db->exec("SET lock_timeout = '10s'");
    $db->beginTransaction();
    echo $db->query('SELECT pg_backend_pid()')->fetchColumn() . "\n";
    fflush(STDOUT);
    try {
        $fresh = stageRename($db, $key, 1, 1, $slug);
        $db->commit();
        echo $fresh ? "applied\n" : "replayed\n";
    } catch (RequestMismatch|StaleRevision $error) {
        $db->rollBack();
        echo $error instanceof RequestMismatch ? "key conflict\n" : "revision conflict\n";
    }
    exit(0);
}

Store::run($socket, static function (Store $store) use ($socket, $inputs): void {
    $first = $store->connect();
    $reader = $store->connect();
    $firstPid = (int) $first->query('SELECT pg_backend_pid()')->fetchColumn();
    $first->exec(file_get_contents(__DIR__ . '/../example/schema.sql'));
    $first->exec("INSERT INTO pages VALUES (1, 'draft', 1)");
    $state = static fn () => $reader->query(
        'SELECT slug, revision, (SELECT count(*) FROM edits), (SELECT count(*) FROM outbox) FROM pages WHERE id = 1'
    )->fetch(PDO::FETCH_NUM);

    foreach ($inputs as $case => [, , $expected]) {
        $first->exec("DELETE FROM outbox; DELETE FROM edits; UPDATE pages SET slug = 'draft', revision = 1");
        $first->beginTransaction();
        same(true, stageRename($first, '42', 1, 1, 'published'));

        // The child opens a new connection. No inherited PDO handle, timing
        // guess or extra database transaction manager participates in the test.
        $process = proc_open(
            [PHP_BINARY, __FILE__, $socket, 'writer', $store->database, $case],
            [STDIN, ['pipe', 'w'], STDERR],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot launch the concurrent writer.');
        }
        try {
            stream_set_timeout($pipes[1], 12);
            $otherPid = (int) fgets($pipes[1]);
            if ($otherPid <= 0) {
                throw new RuntimeException('Second writer did not start.');
            }
            $deadline = microtime(true) + 6;
            $blocked = "SELECT CAST($firstPid = ANY(pg_blocking_pids($otherPid)) AS integer)";
            while ((int) $reader->query($blocked)->fetchColumn() !== 1) {
                if (microtime(true) >= $deadline || feof($pipes[1])) {
                    throw new RuntimeException("No overlap observed for $case.");
                }
                usleep(10000);
            }
            // The competing request is already waiting even though the primary
            // reader still sees neither the page change nor the receipt.
            same(['draft', 1, 0, 0], $state());
            $case === 'first aborts' ? $first->rollBack() : $first->commit();
            $result = trim((string) fgets($pipes[1]));
        } finally {
            if ($first->inTransaction()) {
                $first->rollBack();
            }
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        same(0, $exit);
        same($expected, $result);
        same(['published', 2, 1, 2], $state());
        printf("PASS  PostgreSQL concurrent  %s, second writer %s, one edit and two effects\n", $case, $result);
    }
});
