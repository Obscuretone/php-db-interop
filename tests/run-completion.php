<?php

declare(strict_types=1);

namespace Lab;

use Error;
use Fiber;
use PDO;
use RuntimeException;
use stdClass;

require __DIR__ . '/../src/Outcome.php';
require __DIR__ . '/../src/TransactionCompletionInterface.php';
require __DIR__ . '/Store.php';
require __DIR__ . '/CompletionTrial.php';
require __DIR__ . '/CompletionLog.php';
require __DIR__ . '/CommitFault.php';
require __DIR__ . '/Comparison.php';

function runCase(Store $store, CompletionLog $log, string $case): void
{
    $begin = static fn () => new CompletionTrial($store, $log->report(...));
    $tx = $begin();
    $root = $tx->scope();

    switch ($case) {
        case 'commit':
            $tx->insert(1);
            $log->register($root, 'A');
            $log->step();
            $log->rows();
            $log->step();
            $tx->commit();
            $log->step();
            $log->rows();
            $log->step();
            $log->register($root, 'B');
            break;

        case 'rollback':
            $tx->insert(1);
            $log->register($root, 'A');
            $log->step();
            $cause = new RuntimeException('The edit failed.');
            try {
                throw $cause;
            } catch (RuntimeException $e) {
                same($cause, raises(RuntimeException::class, fn () => $tx->rollback($e)));
                $log->event('caller body error');
            }
            $log->step();
            $log->rows();
            break;

        case 'savepoint-commit':
            $tx->insert(1);
            $log->register($root, 'A');
            $log->step();
            $tx->savepoint();
            $tx->insert(2);
            $log->register($tx->scope(), 'B');
            $log->step();
            $tx->rollbackTo();
            $tx->release();
            $log->step();
            $tx->savepoint();
            $tx->insert(3);
            $log->register($tx->scope(), 'C');
            $log->step();
            $tx->release();
            $log->step();
            $log->register($root, 'D');
            $log->step();
            $tx->commit();
            $log->step();
            $log->rows();
            break;

        case 'released-descendant':
            $log->register($root, 'A');
            $log->step();
            $tx->savepoint();
            $log->register($tx->scope(), 'B');
            $log->step();
            $tx->savepoint();
            $tx->insert(1);
            $log->register($tx->scope(), 'C');
            $log->step();
            $tx->release();
            $tx->rollbackTo();
            $tx->release();
            $log->step();
            $tx->commit();
            $log->step();
            $log->rows();
            break;

        case 'release-then-root-rollback':
            $tx->insert(1);
            $log->register($root, 'A');
            $log->step();
            $tx->savepoint();
            $tx->insert(2);
            $log->register($tx->scope(), 'B');
            $log->step();
            $tx->release();
            $log->step();
            $tx->rollback();
            $log->step();
            $log->rows();
            break;

        case 'savepoint-reuse':
            $log->step();
            $tx->savepoint();
            $old = $tx->scope();
            $log->register($old, 'A');
            $log->step();
            $log->register($root, 'B');
            $log->step();
            $tx->rollbackTo();
            $log->step();
            $fresh = $tx->scope();
            $log->register($old, 'C');
            $log->register($fresh, 'D');
            $log->step();
            $tx->release();
            $log->register($fresh, 'E');
            $log->register($root, 'F');
            $log->step();
            $tx->commit();
            break;

        case 'two-connections':
            $other = $begin();
            $log->step();
            $log->register($root, 'A');
            $log->register($other->scope(), 'B');
            $log->step();
            $other->commit();
            $log->step();
            $tx->rollback();
            break;

        case 'foreign-task':
            $log->register($root, 'A');
            $log->step();
            (new Fiber(fn () => $log->register($root, 'B')))->start();
            $log->step();
            $tx->commit();
            break;

        case 'retry':
            $log->register($root, 'A');
            $log->step();
            // The application decides to retry. Both database attempts are real.
            $tx->rollback();
            $log->step();
            $retry = $begin();
            $log->register($root, 'B');
            $log->register($retry->scope(), 'C');
            $log->step();
            $retry->commit();
            break;

        case 'repeat-registration':
            $same = $log->observer('A');
            $log->register($root, 'A', $same);
            $log->register($root, 'A', $same);
            $log->step();
            $tx->commit();
            break;

        case 'observer-failure':
            $tx->insert(1);
            $problem = new Error('A');
            $log->register($root, 'A', $log->observer('A', static fn () => throw $problem));
            $log->register($root, 'B');
            $log->step();
            $tx->commit();
            $log->step();
            $log->checkReport($problem);
            $log->rows();
            break;

        case 'reentry':
            $inside = static function () use ($log, $root, $begin): void {
                $log->register($root, 'C');
                $nested = $begin();
                $log->register($nested->scope(), 'D');
                $nested->rollback();
            };
            $log->register($root, 'A', $log->observer('A', $inside));
            $log->register($root, 'B');
            $log->step();
            $tx->commit();
            break;

        case 'server-rollback-tag':
            $tx->insert(1);
            $log->register($root, 'A');
            $log->step();
            raises(DuplicatePost::class, fn () => $tx->insert(1));
            $log->step();
            raises(CommitRejected::class, $tx->commit(...));
            $log->event('caller failed');
            $log->step();
            $log->rows();
            break;

        case 'isolated-duplicate':
            $tx->insert(1);
            $log->register($root, 'A');
            $log->step();
            raises(DuplicatePost::class, fn () => $tx->withinSavepoint(function ($child) use ($tx, $log): void {
                $log->register($child, 'B');
                try {
                    $tx->insert(1);
                } finally {
                    $log->step();
                }
            }));
            $log->step();
            $tx->commit();
            $log->step();
            $log->rows();
            break;

        default:
            throw new RuntimeException("Unknown scenario $case");
    }
    $log->step();
}

function interrupted(Store $store, CompletionLog $log, string $case): void
{
    $nested = $case === 'savepoint-uncertain';
    $cut = $case === 'commit-never-arrived' ? 'before' : 'after';
    $error = faultAtCommit($store, $cut, static function (Store $link) use ($log, $nested): array {
        $tx = new CompletionTrial($link, $log->report(...));
        $root = $tx->scope();
        $tx->insert(1);
        $log->register($root, 'A');
        $log->step();
        if ($nested) {
            $tx->savepoint();
            $tx->insert(2);
            $log->register($tx->scope(), 'B');
            $log->step();
            $tx->rollbackTo();
            $tx->release();
            $log->step();
            $tx->savepoint();
            $tx->insert(3);
            $log->register($tx->scope(), 'C');
            $log->step();
            $tx->release();
            $log->register($root, 'D');
            $log->step();
        }
        return [$tx->backendPid(), $tx->commit(...)];
    });
    if (!$error instanceof Uncertain || $error->getPrevious() === null) {
        throw $error;
    }
    $log->event('caller uncertain');
    $log->step();
    if (!$nested) {
        $log->rows();
        $log->step();
    }
}

$cases = [
    'commit', 'rollback', 'savepoint-commit', 'released-descendant',
    'release-then-root-rollback', 'savepoint-reuse', 'two-connections', 'foreign-task',
    'retry', 'repeat-registration', 'observer-failure', 'reentry', 'isolated-duplicate',
];
$cuts = ['savepoint-uncertain', 'commit-never-arrived', 'commit-reply-lost'];
$postgres = [...$cuts, 'server-rollback-tag'];
$json = ($argv[1] ?? '') === '--json';
$socket = $argv[$json ? 2 : 1] ?? null;
$actual = [];
Store::run($socket, static function (Store $store) use ($cases, $cuts, $postgres, &$actual): void {
    $reader = $store->connect();
    $reader->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
    foreach ([...$cases, ...$postgres] as $case) {
        if ($store->socket === null && in_array($case, $postgres, true)) {
            $actual[$case] = (object) ['unsupported' => 'Requires the disposable PostgreSQL fixture.'];
            continue;
        }
        $log = new CompletionLog($reader);
        if (in_array($case, $cuts, true)) {
            interrupted($store, $log, $case);
            if ($case === 'savepoint-uncertain') {
                same([1, 3], $reader->query('SELECT id FROM posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            }
        } else {
            runCase($store, $log, $case);
        }
        $log->checkErrors();
        $actual[$case] = $log->observations();
    }
});

if ($json) {
    echo json_encode($actual, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

// Compare only after the runner has recorded every observation.
$expected = readReport(__DIR__ . '/completion-traces.json');
same([], array_diff_key($expected, $actual));
$unsupported = array_keys(array_filter($actual, static fn ($row) => $row instanceof stdClass));
same($socket === null ? $postgres : [], $unsupported);
same($socket === null ? 3 : 0, compareTraces($expected, $actual));
