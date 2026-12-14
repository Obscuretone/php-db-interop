<?php

declare(strict_types=1);

namespace Lab;

use RuntimeException;

require __DIR__ . '/Store.php';

// A single-use test link inside the launcher's private directory. No TCP,
// configurable target or SQL inspection. The test tells us when COMMIT is next.
$cluster = $argv[1] ?? '';
checkSocket($cluster);
$directory = $cluster . '/link';
if (!is_dir($directory)) {
    mkdir($directory, 0700);
}
$endpoint = $directory . '/.s.PGSQL.55432';

function sendBytes($to, string $bytes): void
{
    while ($bytes !== '') {
        $written = fwrite($to, $bytes);
        if (!$written) {
            throw new RuntimeException('Short write on fixture link.');
        }
        $bytes = substr($bytes, $written);
    }
}

$listener = stream_socket_server('unix://' . $endpoint, $errno, $message);
if (!$listener) {
    throw new RuntimeException($message);
}
try {
    sendBytes(STDOUT, "ready\n");
    $client = stream_socket_accept($listener, 10);
    $server = stream_socket_client('unix://' . $cluster . '/.s.PGSQL.55432', $errno, $message, 5);
    if (!$client || !$server) {
        throw new RuntimeException('Cannot connect the two fixture sockets.');
    }
    $cut = null;
    $submitted = false;
    while (true) {
        $read = [STDIN, $client, $server];
        $write = $except = null;
        if (!stream_select($read, $write, $except, 10)) {
            throw new RuntimeException('Fixture connection stalled.');
        }
        foreach ($read as $source) {
            if ($source === STDIN) {
                $cut = trim((string) fgets(STDIN));
                if (!in_array($cut, ['before', 'after'], true)) {
                    throw new RuntimeException('Expected one fault instruction.');
                }
                sendBytes(STDOUT, "armed\n");
                continue;
            }
            $bytes = fread($source, 65536);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('Unexpected end of fixture session.');
            }
            if ($source === $client) {
                if ($cut === 'before') {
                    // Close both ends before the server sees the command.
                    break 2;
                }
                sendBytes($server, $bytes);
                $submitted = $cut === 'after';
            } elseif ($submitted) {
                // The server answered, but no byte of this reply reaches the client.
                break 2;
            } else {
                sendBytes($client, $bytes);
            }
        }
    }
    fclose($server);
    fclose($client);
} finally {
    fclose($listener);
    unlink($endpoint);
}
