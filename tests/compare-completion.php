<?php

declare(strict_types=1);

// Compare an independent runner's observations with the plan's examples.
// This program does not infer an outcome or issue a database command.
function readReport(string $file): array
{
    $contents = @file_get_contents($file);
    if ($contents === false) {
        throw new RuntimeException("Cannot read $file");
    }
    $data = json_decode($contents, false, 64, JSON_THROW_ON_ERROR);
    if (!$data instanceof stdClass || !(array) $data) {
        throw new InvalidArgumentException("Expected a nonempty JSON object in $file");
    }
    return (array) $data;
}

function compareTraces(array $cases, array $actual): int
{
    $extra = array_diff_key($actual, $cases);
    if ($extra) {
        throw new InvalidArgumentException('Unrecognized cases ' . implode(', ', array_keys($extra)));
    }

    $matched = $failed = $unsupported = $missing = 0;
    foreach ($cases as $id => $steps) {
        if (!array_key_exists($id, $actual)) {
            echo "MISSING  $id\n";
            ++$missing;
            continue;
        }
        $rows = $actual[$id];
        if ($rows instanceof stdClass && array_keys((array) $rows) === ['unsupported']
            && is_string($rows->unsupported) && trim($rows->unsupported) !== '') {
            printf("UNSUPPORTED  %s  %s\n", $id, $rows->unsupported);
            ++$unsupported;
            continue;
        }
        if (!is_array($rows)) {
            throw new InvalidArgumentException("Expected a list of observations for $id");
        }
        foreach ($rows as $events) {
            if (!is_array($events) || count(array_filter($events, 'is_string')) !== count($events)) {
                throw new InvalidArgumentException("Expected a list of strings at each step of $id");
            }
        }
        $expected = array_column($steps, 1);
        if ($expected === $rows) {
            echo "MATCH  $id\n";
            ++$matched;
            continue;
        }
        ++$failed;
        for ($i = 0; $i < max(count($steps), count($rows)); ++$i) {
            if (($expected[$i] ?? null) !== ($rows[$i] ?? null)) {
                printf("FAIL  %s  step %d  %s\n", $id, $i + 1, $steps[$i][0] ?? 'Unexpected extra step');
                printf("  expected %s, observed %s\n",
                    isset($expected[$i]) ? json_encode($expected[$i]) : '<none>',
                    isset($rows[$i]) ? json_encode($rows[$i]) : '<missing>');
                break;
            }
        }
    }

    printf("%d matched, %d failed, %d unsupported, %d missing\n", $matched, $failed, $unsupported, $missing);
    return $failed ? 1 : (($unsupported || $missing) ? 3 : 0);
}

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
