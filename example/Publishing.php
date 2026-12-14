<?php

declare(strict_types=1);

namespace Publishing;

use Closure;
use DomainException;
use LogicException;
use PDO;
use RuntimeException;

// Application decisions. The driver's own exceptions still reach the owner.
final class RequestMismatch extends DomainException
{
}

final class StaleRevision extends DomainException
{
}

/**
 * The caller owns the transaction. True means staged. False means this exact
 * request was already recorded. Neither result is a commit notification.
 */
function stageRename(PDO $db, string $requestId, int $pageId, int $revision, string $newSlug): bool
{
    if (!$db->inTransaction() || $db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
        throw new LogicException('An active transaction and exception mode are required.');
    }
    if ($requestId === '' || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $newSlug)) {
        throw new DomainException('Supply a request ID and a URL slug.');
    }

    // A duplicate request is expected. A duplicate page slug is a real error.
    $claim = $db->prepare(
        'INSERT INTO edits (request_id, page_id, base_revision, new_slug)
         VALUES (?, ?, ?, ?) ON CONFLICT (request_id) DO NOTHING'
    );
    $claim->execute([$requestId, $pageId, $revision, $newSlug]);
    if ($claim->rowCount() === 0) {
        $previous = $db->prepare('SELECT page_id, base_revision, new_slug FROM edits WHERE request_id = ?');
        $previous->execute([$requestId]);
        $row = $previous->fetch(PDO::FETCH_ASSOC);
        if (!$row || [(int) $row['page_id'], (int) $row['base_revision'], $row['new_slug']]
            !== [$pageId, $revision, $newSlug]) {
            throw new RequestMismatch('Request ID already used for different input.');
        }
        return false;
    }

    $read = $db->prepare('SELECT slug FROM pages WHERE id = ? AND revision = ?');
    $read->execute([$pageId, $revision]);
    $oldSlug = $read->fetchColumn();
    $read->closeCursor();
    if ($oldSlug === false) {
        throw new StaleRevision('The page is missing or has changed.');
    }

    // A concurrent writer may have committed between the read and the update.
    $write = $db->prepare('UPDATE pages SET slug = ?, revision = revision + 1 WHERE id = ? AND revision = ?');
    $write->execute([$newSlug, $pageId, $revision]);
    if ($write->rowCount() !== 1) {
        throw new StaleRevision('The page has changed.');
    }

    $enqueue = $db->prepare('INSERT INTO outbox (request_id, destination, payload) VALUES (?, ?, ?)');
    recordEffects($pageId, $oldSlug, $newSlug, static function (string $destination, string $payload) use ($enqueue, $requestId): void {
        $enqueue->execute([$requestId, $destination, $payload]);
    });

    return true;
}

/** The library can enqueue work through a host operation without a database handle. */
function recordEffects(int $pageId, string $oldSlug, string $newSlug, Closure $append): void
{
    $effects = [
        'cache' => ["page:$pageId", "slug:$oldSlug", "slug:$newSlug"],
        'index' => ['/pages/' . rawurlencode($oldSlug), '/pages/' . rawurlencode($newSlug)],
    ];
    foreach ($effects as $destination => $values) {
        $append($destination, json_encode(array_values(array_unique($values)), JSON_THROW_ON_ERROR));
    }
}

/**
 * One worker, one bounded poll. The sink must tolerate a repeated event ID.
 * Run on an independent connection with its own short autocommit statements.
 *
 * @param Closure(string, string, list<string>): void $deliver
 * @return array<string, \Throwable> failures keyed by event ID
 */
function drain(PDO $reader, Closure $deliver): array
{
    if ($reader->inTransaction() || $reader->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
        throw new LogicException('Poll outside a transaction in exception mode.');
    }

    $pending = $reader->query(
        'SELECT request_id, destination, payload FROM outbox
         WHERE sent = 0 ORDER BY request_id, destination LIMIT 100'
    )->fetchAll(PDO::FETCH_ASSOC);
    $ack = $reader->prepare('UPDATE outbox SET sent = 1 WHERE request_id = ? AND destination = ? AND sent = 0');
    $failures = [];
    foreach ($pending as $row) {
        $id = $row['destination'] . '/' . $row['request_id'];
        try {
            $deliver($id, $row['destination'], json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            $failures[$id] = $error;
            continue;
        }
        $ack->execute([$row['request_id'], $row['destination']]);
        if ($ack->rowCount() !== 1) {
            throw new RuntimeException("Could not acknowledge $id.");
        }
    }
    return $failures;
}
