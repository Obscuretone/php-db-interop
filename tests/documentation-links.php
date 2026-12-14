<?php

declare(strict_types=1);

namespace Lab;

use RuntimeException;

// Check the local Markdown links and GitHub heading anchors used by this project.
$root = dirname(__DIR__);
$queue = ["$root/README.md"];
$checked = [];
$links = 0;
while ($file = array_pop($queue)) {
    if (isset($checked[$file])) {
        continue;
    }
    $checked[$file] = true;
    $content = preg_replace('/^\x60{3}.*?^\x60{3}$/ms', '', file_get_contents($file));
    preg_match_all('/\[[^\]]*\]\(([^)\s]+)\)/', $content, $matches);
    foreach ($matches[1] as $link) {
        if (parse_url($link, PHP_URL_SCHEME) !== null) {
            continue;
        }
        [$path, $fragment] = array_pad(explode('#', $link, 2), 2, '');
        $target = $path === '' ? $file : realpath(dirname($file) . '/' . rawurldecode($path));
        if (!$target || !str_starts_with($target, "$root/")) {
            throw new RuntimeException("Missing local target in $file for $link");
        }
        ++$links;
        if (is_dir($target)) {
            $target .= '/README.md';
        }
        if (!is_file($target) || !str_ends_with($target, '.md')) {
            continue;
        }
        $queue[] = $target;
        if ($fragment === '') {
            continue;
        }
        preg_match_all('/^#{1,6} (.+)$/m', file_get_contents($target), $headings);
        $anchors = array_map(
            static fn ($heading) => str_replace(' ', '-', preg_replace('/[^\w -]/u', '', strtolower($heading))),
            $headings[1]
        );
        if (!in_array(rawurldecode($fragment), $anchors, true)) {
            throw new RuntimeException("Missing heading in $target for $link from $file");
        }
    }
}

foreach (['proposed', 'docs', 'docs/research'] as $dir) {
    foreach (glob("$root/$dir/*.md") as $file) {
        if (!isset($checked[$file])) {
            throw new RuntimeException("Cannot reach $file from the project README");
        }
    }
}
printf("PASS  Docs  %d relative links and anchors across %d reachable pages\n", $links, count($checked));
