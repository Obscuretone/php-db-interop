<?php

declare(strict_types=1);

namespace Lab;

use RuntimeException;

require __DIR__ . '/Store.php';

$root = dirname(__DIR__);
$spec = file_get_contents("$root/proposed/database.md");
$readme = file_get_contents("$root/README.md");

function blocks(string $markdown, string $language): array
{
    preg_match_all('/^\x60{3}' . $language . '\n(.*?)^\x60{3}$/ms', $markdown, $matches);
    return $matches[1];
}

$php = blocks($spec, 'php');
$declarations = [
    ['ConnectionInterface'],
    ['Binary'],
    ['StatementInterface'],
    ['ResultInterface'],
    ['ConnectionProviderInterface'],
    ['SchemaInspectorInterface', 'Column'],
    ['SqlStateProviderInterface'],
    ['TransactionManagerInterface'],
];
$prefix = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Obscuretone\\Database;\n\n";
$files = [];
foreach ($declarations as $index => $types) {
    $bodies = [];
    foreach ($types as $type) {
        $path = "$root/src/Database/$type.php";
        $files[] = $path;
        $code = file_get_contents($path);
        same(true, str_starts_with($code, $prefix));
        $bodies[] = substr($code, strlen($prefix));
    }
    same($prefix . implode("\n", $bodies), $php[$index]);
}
sort($files);
same($files, glob("$root/src/Database/*.php"));
echo "PASS  Docs  all public declarations match the database pre-draft\n";

$sample = blocks($readme, 'php')[0];
same($sample, $php[count($declarations)]);
same(true, str_contains(file_get_contents("$root/example/stock-report.php"), $sample));
echo "PASS  Docs  README and specification use the executable stock report\n";

$process = proc_open([PHP_BINARY, "$root/example/inventory.php"], [STDIN, ['pipe', 'w'], STDERR], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Could not start the inventory demo.');
}
$output = stream_get_contents($pipes[1]);
fclose($pipes[1]);
same(0, proc_close($process));
same(blocks($readme, 'text')[0], $output);
echo "PASS  Docs  the quick start produces the published output\n";
