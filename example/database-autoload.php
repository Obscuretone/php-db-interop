<?php

declare(strict_types=1);

// Keep the SQLite demo runnable from a clean checkout without Composer.
spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Obscuretone\\Database\\' => __DIR__ . '/../src/Database/',
        'DatabaseExample\\' => __DIR__ . '/Database/',
    ];
    foreach ($prefixes as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $name = substr($class, strlen($prefix));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) && is_file("$dir$name.php")) {
                require "$dir$name.php";
            }
            return;
        }
    }
});
