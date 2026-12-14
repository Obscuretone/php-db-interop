<?php

declare(strict_types=1);

use function Publishing\drain;
use function Publishing\stageRename;

require __DIR__ . '/example/Publishing.php';

$path = tempnam(sys_get_temp_dir(), 'page-edit-');
if ($path === false) {
    throw new RuntimeException('Could not create a temporary database.');
}
try {
    $writer = new PDO("sqlite:$path");
    $worker = new PDO("sqlite:$path");
    $writer->exec('PRAGMA foreign_keys = ON');
    $writer->exec(file_get_contents(__DIR__ . '/example/schema.sql'));
    $writer->exec("INSERT INTO pages VALUES (1, 'draft', 1)");

    $inspect = static function (string $step) use ($worker): void {
        $page = $worker->query('SELECT slug, revision FROM pages WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $pending = $worker->query('SELECT COUNT(*) FROM outbox WHERE sent = 0')->fetchColumn();
        printf("%-21s /pages/%s  revision %d  pending %d\n", $step, $page['slug'], $page['revision'], $pending);
    };

    $writer->beginTransaction();
    stageRename($writer, 'edit-42', 1, 1, 'published');
    $inspect('Before commit');
    $writer->rollBack();
    $inspect('After rollback');

    $writer->beginTransaction();
    stageRename($writer, 'edit-42', 1, 1, 'published');
    $writer->commit();
    $inspect('After commit');

    // The client missed its response and retries with its original request ID.
    $writer->beginTransaction();
    $fresh = stageRename($writer, 'edit-42', 1, 1, 'published');
    $writer->commit();
    if ($fresh) {
        throw new RuntimeException('The retry created another edit.');
    }
    $inspect('After retry');

    $collect = static function (string $eventId, string $destination, array $values): void {
        printf("%-21s %s\n", $eventId, implode(', ', $values));
    };
    $errors = drain($worker, $collect);
    if ($errors) {
        throw reset($errors);
    }
    $inspect('After delivery');
} finally {
    unset($inspect, $writer, $worker);
    unlink($path);
}
