<?php

declare(strict_types=1);

namespace Lab;

use Error;
use Obscuretone\Transaction\Outcome;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

use function Publishing\wakeAfterCommit;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../example/WakeWorker.php';
require __DIR__ . '/Store.php';
require __DIR__ . '/CompletionTrial.php';

$root = dirname(__DIR__);
$spec = file_get_contents($root . '/docs/research/transaction-completion.md');
preg_match_all('/^\x60{3}php\n(.*?)^\x60{3}$/ms', $spec, $blocks);
$files = ['src/Outcome.php', 'src/TransactionCompletionInterface.php', 'example/WakeWorker.php'];
same(array_map(static fn ($path) => file_get_contents("$root/$path"), $files), $blocks[1]);
echo "PASS  Proposal  PHP declarations and example match the specification\n";

Store::run(null, static function (Store $store): void {
    $reader = $store->connect();
    $reader->exec('CREATE TABLE valid (id INTEGER PRIMARY KEY)');
    $reader->exec('INSERT INTO valid VALUES (1), (2)');
    $reader->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY REFERENCES valid(id) DEFERRABLE INITIALLY DEFERRED)');
    $read = static fn () => $reader->query('SELECT id FROM posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $reports = [];
    $report = static function (Throwable $error) use (&$reports): void {
        $reports[] = $error;
        throw new RuntimeException('Reporting failed.');
    };
    $wakes = [];
    $wake = static function () use (&$wakes, $read): void {
        $wakes[] = $read();
    };

    $tx = new CompletionTrial($store, $report);
    $tx->insert(1);
    wakeAfterCommit($tx->scope(), $wake);
    $tx->savepoint();
    $tx->insert(2);
    wakeAfterCommit($tx->scope(), $wake);
    $tx->rollbackTo();
    $tx->release();
    same([], $wakes);
    $tx->commit();
    same([[1]], $wakes);
    echo "PASS  Proposal  one wake-up after the surviving row becomes visible\n";

    $seen = [];
    $observe = static function (Outcome $result) use (&$seen): void {
        $seen[] = $result;
    };
    $tx = new CompletionTrial($store, $report);
    $tx->insert(3);
    $tx->scope()->onCompletion($observe);
    wakeAfterCommit($tx->scope(), $wake);
    raises(PDOException::class, $tx->commit(...));
    same([Outcome::RolledBack], $seen);
    same([1], $read());
    same([[1]], $wakes);
    same([], $reports);
    echo "PASS  Proposal  rejected SQLite commit is rolled back before delivery\n";

    $body = new RuntimeException('Application failed.');
    $observer = new Error('Cleanup failed.');
    $tx = new CompletionTrial($store, $report);
    $tx->insert(2);
    $tx->scope()->onCompletion(static fn (Outcome $outcome) => throw $observer);
    $tx->scope()->onCompletion($observe);
    same($body, raises(RuntimeException::class, fn () => $tx->rollback($body)));
    same([$observer], $reports);
    same([Outcome::RolledBack, Outcome::RolledBack], $seen);
    same([1], $read());
    echo "PASS  Proposal  observer and reporter failures preserve the original body error\n";
});
