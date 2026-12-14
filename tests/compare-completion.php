<?php

declare(strict_types=1);

require __DIR__ . '/Comparison.php';

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tests/compare-completion.php observations.json\n");
    exit(2);
}

try {
    exit(compareTraces(readReport(__DIR__ . '/completion-traces.json'), readReport($argv[1])));
} catch (JsonException | InvalidArgumentException | RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}
