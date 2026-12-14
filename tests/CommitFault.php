<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use RuntimeException;
use Throwable;

function faultAtCommit(Store $store, string $cut, Closure $prepare): Throwable
{
    $path = $store->socket;
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/commit-link.php', $path],
        [['pipe', 'r'], ['pipe', 'w'], STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the local fault fixture.');
    }
    try {
        stream_set_timeout($pipes[1], 12);
        same("ready\n", fgets($pipes[1]));
        [$pid, $commit] = $prepare($store->throughTestLink());
        if (!is_int($pid) || $pid < 1) {
            throw new RuntimeException('Expected a fixture backend PID.');
        }

        // Wait until every previous statement has returned before arming.
        fwrite($pipes[0], $cut . "\n");
        same("armed\n", fgets($pipes[1]));
        $exception = raises(Throwable::class, $commit);
        unset($commit);
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        $exit = proc_close($process);
    }
    same(0, $exit);

    // Test instrumentation only. An application cannot use the presence or
    // absence of a row while COMMIT is still in flight to decide the outcome.
    $reader = $store->connect();
    $deadline = microtime(true) + 5;
    while ((int) $reader->query("SELECT count(*) FROM pg_stat_activity WHERE pid = $pid")->fetchColumn() > 0) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Original backend is still active.');
        }
        usleep(10000);
    }
    return $exception;
}
