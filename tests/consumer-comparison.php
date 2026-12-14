<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use Illuminate\Database\DatabaseTransactionsManager;
use LogicException;
use Obscuretone\Transaction\Outcome;
use Obscuretone\Transaction\TransactionCompletionInterface;
use RuntimeException;
use Throwable;

use function Publishing\recordEffects;

require __DIR__ . '/OrmWriters.php';
require __DIR__ . '/../example/Publishing.php';

// Deliberately use the same owner for all three shapes. This compares the
// consumer boundary. The fixture supplies the result, including uncertainty.
final class Attempt implements TransactionCompletionInterface
{
    private ?array $callbacks = [];

    public function __construct(private readonly bool $rejectSecond = false)
    {
    }

    public function onCompletion(Closure $observer): void
    {
        if ($this->callbacks === null || ($this->rejectSecond && count($this->callbacks) === 1)) {
            throw new LogicException('Registration unavailable.');
        }
        $this->callbacks[] = $observer;
    }

    public function afterCommit(Closure $observer): void
    {
        $this->onCompletion(static function (Outcome $outcome) use ($observer): void {
            if ($outcome === Outcome::Committed) {
                $observer();
            }
        });
    }

    /** @return list<Throwable> */
    public function finish(Outcome $outcome): array
    {
        $observers = $this->callbacks ?? throw new LogicException('Attempt already closed.');
        $this->callbacks = null;
        $errors = [];
        foreach ($observers as $observer) {
            try {
                $observer($outcome);
            } catch (Throwable $e) {
                $errors[] = $e;
            }
        }
        return $errors;
    }
}

final class Consumers
{
    public array $urls = [];
    public array $pending = [];
    public array $invalidated = [];
    public array $revalidate = [];

    public function stage(Closure|TransactionCompletionInterface $registration, array $change, bool $collectorFails): void
    {
        $register = $registration instanceof TransactionCompletionInterface
            ? $registration->onCompletion(...)
            : $registration;
        [$id, $old, $new] = $change;
        $items = [];
        recordEffects($id, $old, $new, static function (string $target, string $payload) use (&$items): void {
            $items[$target] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        });
        $urls = $items['index'];
        $register(function (Outcome $outcome) use ($urls, $collectorFails): void {
            if ($outcome === Outcome::Committed) {
                if ($collectorFails) {
                    throw new RuntimeException('Collector failed.');
                }
                $this->urls = $urls;
            }
        });

        // Reuse one cache object across attempts. A pending tag bypasses reads.
        foreach ($items['cache'] as $tag) {
            if (!isset($this->pending[$tag])) {
                $this->pending[$tag] = $tag;
            }
        }
        try {
            $register(function (Outcome $outcome): void {
                try {
                    if ($outcome === Outcome::Committed) {
                        $this->invalidated = array_values($this->pending);
                    } elseif ($outcome === Outcome::Unknown) {
                        $this->revalidate = array_values($this->pending);
                    }
                } finally {
                    $this->pending = [];
                }
            });
        } catch (Throwable $error) {
            $this->pending = [];
            throw $error;
        }
    }
}

function registrar(Attempt $attempt, string $shape): Closure|TransactionCompletionInterface
{
    return match ($shape) {
        'typed' => $attempt,
        'closure' => $attempt->onCompletion(...),
        default => static fn (Closure $notify) => $attempt->afterCommit(
            static fn () => $notify(Outcome::Committed)
        ),
    };
}

function compareConsumers(Store $store, string $host): void
{
    $reader = $store->connect();
    $reader->exec("CREATE TABLE posts (id INTEGER PRIMARY KEY, slug TEXT NOT NULL); INSERT INTO posts VALUES (1, 'draft')");
    [$db, $rename] = $host === 'Eloquent'
        ? eloquentWriter($store, new DatabaseTransactionsManager(), null)
        : doctrineWriter($store, $host, null);

    $tags = ['page:1', 'slug:draft', 'slug:published'];
    foreach (['closure', 'typed', 'commit only', 'commit plus cleanup'] as $shape) {
        foreach (['commit', 'rollback', 'discard child', 'release then rollback', 'unknown committed',
                  'unknown aborted', 'reject cache', 'collector fails'] as $case) {
            $reader->exec("UPDATE posts SET slug = 'draft' WHERE id = 1");
            $consumer = new Consumers();
            $attempt = new Attempt($case === 'reject cache');
            $commitOnly = str_starts_with($shape, 'commit');
            $register = registrar($attempt, $shape);
            $commits = in_array($case, ['commit', 'unknown committed', 'collector fails'], true);
            $unknown = str_starts_with($case, 'unknown');
            $db->beginTransaction();
            if (in_array($case, ['discard child', 'release then rollback'], true)) {
                $db->beginTransaction();
            }
            $change = $rename();
            $stage = static fn () => $consumer->stage($register, $change, $case === 'collector fails');
            if ($case === 'reject cache') {
                raises(LogicException::class, $stage);
            } else {
                $stage();
                same($tags, array_values($consumer->pending));
            }
            if ($case === 'discard child') {
                $db->rollBack();
            } elseif ($case === 'release then rollback') {
                $db->commit();
            }
            same([], $consumer->urls);
            same([], $consumer->invalidated);
            ($commits || $case === 'discard child') ? $db->commit() : $db->rollBack();
            $result = $unknown ? Outcome::Unknown : ($commits ? Outcome::Committed : Outcome::RolledBack);
            try {
                $errors = $attempt->finish($result);
            } finally {
                // A host can explicitly release a single batch on every exit.
                if ($shape === 'commit plus cleanup') {
                    $consumer->pending = [];
                }
            }
            same($commits ? 'published' : 'draft', $reader->query('SELECT slug FROM posts')->fetchColumn());
            same($case === 'collector fails' ? 1 : 0, count($errors));
            same($case === 'commit' ? ['/pages/draft', '/pages/published'] : [], $consumer->urls);
            same($result === Outcome::Committed ? $tags : [], $consumer->invalidated);
            same($unknown && !$commitOnly ? $tags : [], $consumer->revalidate);
            $left = $shape === 'commit only' && $result !== Outcome::Committed && $case !== 'reject cache';
            same($left ? $tags : [], array_values($consumer->pending));
            raises(LogicException::class, static fn () => $attempt->onCompletion(static fn () => null));
            printf("PASS  %s  %-19s  %-21s  pending=%d  revalidate=%d\n",
                $host, $shape, $case, count($consumer->pending), count($consumer->revalidate));
            if ($result === Outcome::RolledBack) {
                $retry = new Attempt();
                $db->beginTransaction();
                $consumer->stage(registrar($retry, $shape), $rename(), false);
                $db->commit();
                same([], $retry->finish(Outcome::Committed));
                same($tags, $consumer->invalidated);
                same([], $consumer->pending);
                same(['/pages/draft', '/pages/published'], $consumer->urls);
            }
        }
    }
}

foreach (['pdo_sqlite', 'Eloquent'] as $host) {
    Store::run(null, static fn (Store $store) => compareConsumers($store, $host));
}
